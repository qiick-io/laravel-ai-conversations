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
use Qiick\AiConversations\Events\ConversationChangedEvent;
use Qiick\AiConversations\Models\ConversationContext;

/** @api Removes complete conversation histories and the SDK messages that have no foreign key. */
final readonly class ConversationLifecycleService
{
    public function __construct(private ConversationAccessService $access, private ConversationAuditService $audit) {}

    /** @param list<string> $conversationIds */
    public function deleteSelected(object $participant, array $conversationIds): int
    {
        $actor = $this->access->authorizeActor();
        $connection = $this->connection();

        return $connection->transaction(function () use ($actor, $participant, $conversationIds): int {
            $this->access->policy()->lockActor($actor);
            $resolvedIds = [];

            foreach ($conversationIds as $id) {
                $conversation = $this->access->find($participant, $id);

                if ($conversation !== null) {
                    $resolvedIds[] = $conversation->getKey();
                }
            }

            return $this->remove($this->access->forActor($actor)->whereKey($resolvedIds), 'deleted')['conversations'];
        });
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
     * Caller holds the transaction. Acquire the same parent locks as the SDK decorator and
     * recheck the caller's selector under those locks before removing any message.
     *
     * @internal
     *
     * @param  Builder<Conversation>  $conversations
     * @param  'deleted'|'pruned'|null  $action
     * @return array{conversations: int, contexts: int, messages: int}
     */
    public function remove(Builder $conversations, ?string $action = null, bool $isDryRun = false): array
    {
        $ids = $conversations->reorder('id')->lockForUpdate()->pluck('id')->all();
        $contexts = ConversationContext::query()->whereIn('conversation_id', $ids);
        $messages = ConversationMessage::query()->whereIn('conversation_id', $ids);

        if ($isDryRun) {
            return ['conversations' => count($ids), 'contexts' => $contexts->count(), 'messages' => $messages->count()];
        }

        $contextRows = $contexts->get(['public_id', 'organisation_id']);
        $counts = [
            'contexts' => $contextRows->count(),
            'messages' => $messages->toBase()->delete(),
            'conversations' => Conversation::query()->whereKey($ids)->toBase()->delete(),
        ];

        if ($action !== null) {
            foreach ($contextRows as $context) {
                $this->audit->record($this->connection(), new ConversationChangedEvent($action, $context->public_id, $context->organisation_id));
            }
        }

        return $counts;
    }

    public function prune(int $retentionDays, bool $isDryRun = false): int
    {
        if ($retentionDays < 1) {
            throw new InvalidArgumentException('Conversation retention must be at least one day.');
        }

        $cutoff = now()->subDays($retentionDays);
        $expired = Conversation::query()->useWritePdo()->where('updated_at', '<', $cutoff);
        $orphanMessages = $this->orphanMessages()->where('updated_at', '<', $cutoff);

        if ($isDryRun) {
            return $expired->count() + $orphanMessages->count();
        }

        $deleted = 0;
        $expired->select('id')->chunkById(250, function (Collection $conversations) use ($expired, &$deleted): void {
            $deleted += $this->connection()->transaction(
                fn (): int => $this->remove((clone $expired)->whereKey($conversations->modelKeys()), 'pruned')['conversations'],
            );
        });
        $orphanMessages->select('id')->chunkById(250, function (Collection $messages) use ($orphanMessages, &$deleted): void {
            $deleted += (clone $orphanMessages)->whereKey($messages->modelKeys())->toBase()->delete();
        });

        return $deleted;
    }
}
