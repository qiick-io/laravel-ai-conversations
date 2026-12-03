<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Export;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Services\ConversationAccessService;
use Qiick\AiConversations\Services\ConversationLifecycleService;

/** @api Returns the user's provided and observed AI conversation data across organisations. */
final readonly class ConversationExporterService
{
    public function __construct(private ConversationAccessService $access, private ConversationLifecycleService $lifecycle) {}

    /**
     * Authorize the data-subject request in the host before exporting. A host may project
     * specific safe context metadata its own product stores. SDK tool traces and raw
     * provider metadata are outside the export.
     *
     * @param  (Closure(ConversationContext): array<string, scalar|null>)|null  $contextMetadata
     * @return array<string, array{basis: 'observed', rows: list<array<string, scalar|null>>}>
     */
    public function export(object $participant, ?Closure $contextMetadata = null): array
    {
        $participantType = Conversation::participantType($participant);
        $participantId = Conversation::participantKey($participant);
        $owned = $this->access->ownedBy($participantType, $participantId);
        $conversationIds = (clone $owned)->select('id');

        return $this->lifecycle->connection()->transaction(fn (): array => [
            (new Conversation)->getTable() => ['basis' => 'observed', 'rows' => array_values((clone $owned)->orderBy('id')
                ->get(['id', 'title', 'created_at', 'updated_at'])->map(fn (Conversation $conversation): array => [
                    'id' => $this->stringValue($conversation->getKey()),
                    'title' => $this->stringValue($conversation->getAttribute('title')),
                    'created_at' => $this->instant($conversation->getAttribute('created_at')),
                    'updated_at' => $this->instant($conversation->getAttribute('updated_at')),
                ])->all())],
            ConversationContext::TABLE => ['basis' => 'observed', 'rows' => array_values(ConversationContext::query()->useWritePdo()
                ->whereIn('conversation_id', $conversationIds)->orderBy('id')->get()->map(fn (ConversationContext $context): array => [
                    'conversation_id' => $context->conversation_id,
                    'public_id' => $context->public_id,
                    'organisation_id' => $context->organisation_id,
                    'schema_version' => $context->schema_version,
                    'created_at' => $this->utcDateTime($context->getRawOriginal('created_at')),
                    'updated_at' => $this->utcDateTime($context->getRawOriginal('updated_at')),
                ] + ($contextMetadata === null ? [] : $contextMetadata($context)))->all())],
            (new ConversationMessage)->getTable() => ['basis' => 'observed', 'rows' => array_values(ConversationMessage::query()->useWritePdo()
                ->where('participant_type', $participantType)->where('participant_id', $participantId)
                ->where(fn (Builder $messages): Builder => $messages->whereIn('conversation_id', $conversationIds)
                    ->orWhereIn('id', $this->lifecycle->orphanMessages()->select('id')))
                ->orderBy('id')->get(['conversation_id', 'role', 'content', 'created_at'])->map(fn (ConversationMessage $message): array => [
                    'basis' => $message->getAttribute('role') === 'user' ? 'provided' : 'observed',
                    'conversation_id' => $this->stringValue($message->getAttribute('conversation_id')),
                    'role' => $this->stringValue($message->getAttribute('role')),
                    'content' => $this->stringValue($message->getAttribute('content')),
                    'created_at' => $this->instant($message->getAttribute('created_at')),
                ])->all())],
        ]);
    }

    private function stringValue(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private function instant(mixed $value): ?string
    {
        return $value instanceof DateTimeInterface ? CarbonImmutable::instance($value)->utc()->toRfc3339String() : null;
    }

    private function utcDateTime(mixed $value): ?string
    {
        return is_string($value) ? CarbonImmutable::parse($value, 'UTC')->toRfc3339String() : null;
    }
}
