<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Export;

use Carbon\CarbonImmutable;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Services\ConversationLifecycleService;
use Qiick\AiConversations\Services\ConversationSubjectService;
use SensitiveParameter;

/** @api Returns the user's provided and observed AI conversation data across organisations. */
final readonly class AiConversationsExporter
{
    public function __construct(private ConversationSubjectService $subject, private ConversationLifecycleService $lifecycle) {}

    /**
     * The host authorizes the data-subject request and exports host metadata separately.
     *
     * @param  list<string>  $publicIds
     * @return array<string, array{basis: 'observed', rows: list<array<string, scalar|null>>}>
     */
    public function export(
        #[SensitiveParameter] string $userId,
        #[SensitiveParameter] string $userPublicId,
        #[SensitiveParameter] array $publicIds = [],
        #[SensitiveParameter] ?string $organisationId = null,
    ): array {
        $this->subject->validate($userId, $userPublicId, $publicIds, $organisationId);
        $owned = $this->subject->conversations($userId, $organisationId);
        $messages = $this->subject->messages($userId, $organisationId);

        return $this->lifecycle->connection()->transaction(function () use ($owned, $messages): array {
            $conversations = $owned->orderBy('id')->get(['id', 'title', 'created_at', 'updated_at'])->keyBy('id');
            $contexts = ConversationContext::query()->useWritePdo()
                ->whereIn('conversation_id', (clone $owned)->reorder()->select('id'))->orderBy('id')->get()->keyBy('conversation_id');
            $messageRows = $messages->select(['conversation_id', 'role', 'content', 'created_at'])->withExists('conversation')->orderBy('id')->get();

            return [
                (new Conversation)->getTable() => ['basis' => 'observed', 'rows' => [...$conversations->map(fn (Conversation $conversation): array => [
                    'id' => $this->stringValue($conversation->getRawOriginal('id')),
                    'conversation_public_id' => $contexts->get($this->stringValue($conversation->getRawOriginal('id')))?->public_id,
                    'title' => $this->stringValue($conversation->getRawOriginal('title')),
                    'created_at' => $this->utcDateTime($conversation->getRawOriginal('created_at')),
                    'updated_at' => $this->utcDateTime($conversation->getRawOriginal('updated_at')),
                ])->values()->all()]],
                ConversationContext::TABLE => ['basis' => 'observed', 'rows' => [...$contexts->map(fn (ConversationContext $context): array => [
                    'conversation_id' => $context->conversation_id,
                    'public_id' => $context->public_id,
                    'organisation_id' => $context->organisation_id,
                    'schema_version' => $context->schema_version,
                    'created_at' => $this->utcDateTime($context->getRawOriginal('created_at')),
                    'updated_at' => $this->utcDateTime($context->getRawOriginal('updated_at')),
                ])->values()->all()]],
                (new ConversationMessage)->getTable() => ['basis' => 'observed', 'rows' => [...$messageRows->map(function (ConversationMessage $message) use ($conversations, $contexts): array {
                    $conversationId = $this->stringValue($message->getRawOriginal('conversation_id'));
                    $role = $message->role;

                    return [
                        'basis' => $role === 'user' ? 'provided' : 'observed',
                        'conversation_id' => $message->getAttribute('conversation_exists') === true && ! $conversations->has($conversationId ?? '') ? null : $conversationId,
                        'conversation_public_id' => $contexts->get($conversationId)?->public_id,
                        'role' => $role,
                        'content' => $message->content,
                        'created_at' => $this->utcDateTime($message->getRawOriginal('created_at')),
                    ];
                })->all()]],
            ];
        });
    }

    private function stringValue(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private function utcDateTime(mixed $value): ?string
    {
        return is_string($value) ? CarbonImmutable::parse($value, 'UTC')->toRfc3339String() : null;
    }
}
