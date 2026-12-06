<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Erasure;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Qiick\AiConversations\Events\SubjectErasedEvent;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Services\ConversationAuditService;
use Qiick\AiConversations\Services\ConversationLifecycleService;
use Qiick\AiConversations\Services\ConversationSubjectService;
use RuntimeException;
use SensitiveParameter;

/** @api Removes identifiable histories for a data subject under the fleet erasure contract. */
final readonly class AiConversationsEraser
{
    public const string DELETE = 'delete';

    public const string ANONYMISE = 'anonymise';

    public function __construct(
        private ConversationSubjectService $subject,
        private ConversationLifecycleService $lifecycle,
        private ConversationAuditService $audit,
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
        $this->validate($mode, $identifiers);
        $this->subject->validate($userId, $userPublicId, $publicIds, $organisationId);
        $conversations = $this->subject->conversations($userId, $organisationId);
        $messages = $this->subject->messages($userId, $organisationId);
        $connection = $this->lifecycle->connection();

        try {
            return $connection->transaction(function () use ($connection, $conversations, $messages, $mode, $dryRun): ErasureReport {
                $counts = $this->lifecycle->remove(clone $conversations, isDryRun: $dryRun);

                // A dry run already counted all messages under subject-owned parents.
                $counts['messages'] += $dryRun
                    ? $messages->whereNotIn('conversation_id', $conversations->select('id'))->count()
                    : $messages->toBase()->delete();

                $report = new ErasureReport('qiick/laravel-ai-conversations', $mode, $dryRun, [
                    (new Conversation)->getTable() => $this->counts($counts['conversations']),
                    ConversationContext::TABLE => $this->counts($counts['contexts']),
                    (new ConversationMessage)->getTable() => $this->counts($counts['messages']),
                ]);

                if (! $dryRun) {
                    $this->audit->afterCommit($connection, 'dispatch the subject erasure event', fn () => $this->events->dispatch(new SubjectErasedEvent($report)));
                    $this->lifecycle->forgetArtifacts($counts['artifacts']);
                }

                return $report;
            });
        } catch (QueryException $exception) {
            // QueryException includes bindings, which can include a subject identifier.
            $failure = new RuntimeException('Could not erase AI conversations (SQLSTATE '.$exception->getCode().').');
            report($failure);

            throw $failure;
        }
    }

    /**
     * @param  list<mixed>  $identifiers
     */
    private function validate(string $mode, array $identifiers): void
    {
        if (! in_array($mode, [self::DELETE, self::ANONYMISE], true)) {
            throw new InvalidArgumentException('The erasure mode must be delete or anonymise.');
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
