<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Qiick\AiConversations\Contracts\ConversationArtifactEraserContract;
use Qiick\AiConversations\Data\ConversationArtifactData;
use Qiick\AiConversations\Enums\ConversationActionEnum;
use Qiick\AiConversations\Enums\ConversationOperationEnum;
use Qiick\AiConversations\Events\ConversationChangedEvent;
use Qiick\AiConversations\Models\ConversationContext;

/** @api Removes complete conversation histories and the SDK messages that have no foreign key. */
final readonly class ConversationLifecycleService
{
    /** @internal Caps bind parameters and fetch sizes. PCOV cannot attribute constant declarations to the batch tests. */
    public const int BATCH_SIZE = 250; // @pest-mutate-ignore:IncrementInteger,DecrementInteger

    public function __construct(
        private ConversationAccessService $access,
        private ConversationAuditService $audit,
        private ?ConversationArtifactEraserContract $artifacts = null,
    ) {}

    /** @param list<string> $conversationIds */
    public function deleteSelected(object $participant, array $conversationIds): int
    {
        $actor = $this->access->authorizeActor();
        $connection = $this->connection();

        return $connection->transaction(function () use ($actor, $participant, $conversationIds): int {
            $resolvedIds = [];

            foreach ($conversationIds as $id) {
                $conversationId = $this->access->find($participant, $id)?->getKey();

                if (is_string($conversationId)) {
                    $resolvedIds[] = $conversationId;
                }
            }

            $resolvedIds = array_unique($resolvedIds);
            sort($resolvedIds);
            $deleted = 0;

            foreach (array_chunk($resolvedIds, self::BATCH_SIZE) as $ids) {
                foreach ($ids as $id) {
                    $this->access->authorizeStored($actor, $id, ConversationOperationEnum::Delete);
                }

                $deleted += $this->removeAndNotify($this->access->forActor($actor)->whereKey($ids), ConversationActionEnum::Deleted);
            }

            return $deleted;
        });
    }

    /**
     * The host authorizes offboarding and stops new writes for this organisation
     * before deleting its histories. Includes contexts from unknown format versions.
     */
    public function deleteForOrganisation(string $organisationId): int
    {
        if (! ConversationAccessService::isCanonicalUuid($organisationId)) {
            throw new InvalidArgumentException('The organisation ID must be a lowercase UUID.');
        }

        return $this->connection()->transaction(fn (): int => $this->removeAndNotify(
            Conversation::query()->whereIn('id', $this->access->organisationConversationIds($organisationId, isInteractive: false)),
            ConversationActionEnum::Deleted,
        ));
    }

    /**
     * @internal
     *
     * @return Builder<ConversationMessage>
     */
    public function orphanMessages(): Builder
    {
        return ConversationMessage::query()->useWritePdo()->whereNotExists(
            Conversation::query()->whereColumn((new Conversation)->getQualifiedKeyName(), (new ConversationMessage)->qualifyColumn('conversation_id')),
        );
    }

    /** @internal */
    public function connection(): Connection
    {
        return DB::connection((new ConversationContext)->getConnectionName());
    }

    /**
     * @internal
     *
     * @param  Builder<Conversation>  $conversations
     */
    public function removeAndNotify(Builder $conversations, ConversationActionEnum $action): int
    {
        $removed = $this->remove($conversations, $action);
        $this->forgetArtifacts($removed['artifacts']);

        return $removed['conversations'];
    }

    /**
     * Caller holds the transaction. Acquire the same parent locks as the SDK decorator and
     * recheck the caller's selector under those locks before removing any message.
     *
     * @internal
     *
     * @param  Builder<Conversation>  $conversations
     * @return array{conversations: int, contexts: int, messages: int, artifacts: list<ConversationArtifactData>}
     */
    public function remove(Builder $conversations, ?ConversationActionEnum $action = null, bool $isDryRun = false): array
    {
        $counts = ['conversations' => 0, 'contexts' => 0, 'messages' => 0, 'artifacts' => []];
        $conversations->select('id')->reorder('id')->lockForUpdate()
            ->chunkById(self::BATCH_SIZE, function (Collection $batch) use (&$counts, $action, $isDryRun): void {
                $ids = $batch->modelKeys();
                $contexts = ConversationContext::query()->whereIn('conversation_id', $ids);
                $messages = ConversationMessage::query()->whereIn('conversation_id', $ids);

                if ($isDryRun) {
                    $counts['conversations'] += $batch->count();
                    $counts['contexts'] += $contexts->count();
                    $counts['messages'] += $messages->count();

                    return;
                }

                if ($action !== null || $this->artifacts !== null) {
                    $contextRows = $contexts->get(['conversation_id', 'public_id', 'organisation_id'])->keyBy('conversation_id');

                    foreach ($ids as $id) {
                        $context = $contextRows->get($id);

                        if ($action !== null && $context !== null) {
                            $this->audit->record($this->connection(), new ConversationChangedEvent($action, $context->public_id, $context->organisation_id));
                        }

                        if ($this->artifacts !== null) {
                            $counts['artifacts'][] = new ConversationArtifactData(strval($id), $context?->public_id, $context?->organisation_id);
                        }
                    }
                }

                $counts['contexts'] += $contexts->toBase()->delete();
                $counts['messages'] += $messages->toBase()->delete();
                $counts['conversations'] += Conversation::query()->whereKey($ids)->toBase()->delete();
            });

        return $counts;
    }

    /**
     * @internal Queue cleanup after the caller has registered its audit events.
     *
     * @param  list<ConversationArtifactData>  $conversations
     */
    public function forgetArtifacts(array $conversations): void
    {
        $artifacts = $this->artifacts;

        if ($artifacts === null) {
            return;
        }

        foreach (array_chunk($conversations, self::BATCH_SIZE) as $batch) {
            $this->audit->afterCommit($this->connection(), 'forget host conversation artifacts', static fn () => $artifacts->forget($batch));
        }
    }
}
