<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Erasure;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Qiick\AiConversations\Events\SubjectErasedEvent;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Services\ConversationAccessService;
use Qiick\AiConversations\Services\ConversationLifecycleService;
use RuntimeException;
use SensitiveParameter;

/** @api Removes identifiable histories for a data subject under the fleet erasure contract. */
final readonly class AiConversationsEraser
{
    public const string DELETE = 'delete';

    public const string ANONYMISE = 'anonymise';

    public function __construct(
        private ConversationAccessService $access,
        private ConversationLifecycleService $lifecycle,
        private Dispatcher $events,
    ) {}

    /**
     * The host must deactivate the person and serialize against new writes before erasing.
     * Both modes delete the contents because removing the author alone leaves identifying text.
     *
     * @param  list<mixed>  $publicIds
     * @param  list<mixed>  $identifiers
     */
    public function erase(
        #[SensitiveParameter] string $userId,
        #[SensitiveParameter] string $userPublicId,
        #[SensitiveParameter] string $mode,
        #[SensitiveParameter] array $publicIds = [],
        #[SensitiveParameter] array $identifiers = [],
        #[SensitiveParameter] ?string $organisationId = null,
        bool $dryRun = false,
    ): ErasureReport {
        $this->validate($userId, $userPublicId, $mode, $publicIds, $identifiers, $organisationId);
        $connection = $this->lifecycle->connection();
        $configuredType = config()->string('ai-conversations.participant_type');
        $alias = array_search($configuredType, Relation::morphMap(), true);
        $participantType = $alias === false ? $configuredType : (string) $alias;

        try {
            return $connection->transaction(function () use ($connection, $userId, $participantType, $mode, $organisationId, $dryRun): ErasureReport {
                $conversations = $this->access->ownedBy($participantType, $userId);

                if ($organisationId !== null) {
                    $conversations->whereIn('id', $this->access->organisationConversationIds(strtolower($organisationId)));
                }

                $counts = $this->lifecycle->remove($conversations, isDryRun: $dryRun);

                if ($organisationId === null) {
                    $orphans = $this->lifecycle->orphanMessages()->where('participant_type', $participantType)->where('participant_id', $userId);
                    $counts['messages'] += $dryRun ? $orphans->count() : $orphans->toBase()->delete();
                }

                $report = new ErasureReport('qiick/laravel-ai-conversations', $mode, $dryRun, [
                    (new Conversation)->getTable() => $this->counts($counts['conversations']),
                    ConversationContext::TABLE => $this->counts($counts['contexts']),
                    (new ConversationMessage)->getTable() => $this->counts($counts['messages']),
                ]);

                if (! $dryRun) {
                    $connection->afterCommit(fn () => $this->events->dispatch(new SubjectErasedEvent($report)));
                }

                return $report;
            });
        } catch (QueryException) {
            throw new RuntimeException('Could not erase AI conversations.');
        }
    }

    /**
     * @param  list<mixed>  $publicIds
     * @param  list<mixed>  $identifiers
     */
    private function validate(string $userId, string $userPublicId, string $mode, array $publicIds, array $identifiers, ?string $organisationId): void
    {
        if (! in_array($mode, [self::DELETE, self::ANONYMISE], true)) {
            throw new InvalidArgumentException('The erasure mode must be delete or anonymise.');
        }

        if (! ctype_digit($userId)) {
            throw new InvalidArgumentException('The subject key must be numeric.');
        }

        foreach ([$userPublicId, ...$publicIds] as $publicId) {
            if (! is_string($publicId) || ! Str::isUuid($publicId)) {
                throw new InvalidArgumentException('Every public ID must be a UUID.');
            }
        }

        if ($organisationId !== null && ! Str::isUuid($organisationId)) {
            throw new InvalidArgumentException('The organisation ID must be a UUID.');
        }

        foreach ($identifiers as $identifier) {
            if (! is_string($identifier) || trim($identifier) === '') {
                throw new InvalidArgumentException('Every identifier must be non-empty.');
            }
        }
    }

    /** @return array{deleted: int, anonymised: 0, kept: 0, reason: null} */
    private function counts(int $deleted): array
    {
        return ['deleted' => $deleted, 'anonymised' => 0, 'kept' => 0, 'reason' => null];
    }
}
