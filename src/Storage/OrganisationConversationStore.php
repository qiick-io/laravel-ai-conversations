<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Storage;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Connection;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Contracts\PaginatesConversations;
use Laravel\Ai\Contracts\ResolvesPendingApprovals;
use Laravel\Ai\Contracts\VerifiesConversationOwnership;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Storage\StoredMessage;
use Qiick\AiConversations\Data\ConversationActorData;
use Qiick\AiConversations\Enums\ConversationActionEnum;
use Qiick\AiConversations\Enums\ConversationOperationEnum;
use Qiick\AiConversations\Enums\ConversationStatusEnum;
use Qiick\AiConversations\Events\ConversationChangedEvent;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Services\ConversationAccessService;
use Qiick\AiConversations\Services\ConversationAuditService;
use RuntimeException;
use Throwable;

/** @internal Decorates the SDK store and retains all its optional capability interfaces. */
final readonly class OrganisationConversationStore implements ConversationStore, PaginatesConversations, ResolvesPendingApprovals, VerifiesConversationOwnership
{
    public function __construct(
        private UtcDatabaseConversationStore $store,
        private ConversationAccessService $access,
        private ConversationAuditService $audit,
    ) {}

    /** @param class-string<Agent> $agent */
    public function latestConversationId(string $participantType, string|int $participantId, string $agent): ?string
    {
        $actor = $this->access->actor();

        if ($actor === null || ! $actor->matches($participantType, $participantId)) {
            return null;
        }

        $id = ConversationMessage::query()->useWritePdo()
            ->whereIn('conversation_id', $this->access->forActor($actor)->select('id'))
            ->where('participant_type', $participantType)->where('participant_id', $participantId)->where('agent', $agent)
            ->orderByDesc('id')->value('conversation_id');

        return is_string($id) ? $id : null;
    }

    public function conversationBelongsTo(string $conversationId, ?string $participantType, string|int|null $participantId): bool
    {
        $actor = $this->access->actor();

        return $actor !== null && $actor->matches($participantType, $participantId)
            && ConversationAccessService::isCanonicalUuid($conversationId)
            && $this->access->forActor($actor)->whereKey($conversationId)->exists();
    }

    public function storeConversation(?string $participantType, string|int|null $participantId, string $title, ?string $id = null): string
    {
        $actor = $this->authorizeParticipant($participantType, $participantId);

        if ($id !== null && ! ConversationAccessService::isCanonicalUuid($id)) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }

        $connection = $this->connection();

        return $connection->transaction(function () use ($actor, $title, $id, $connection): string {
            $this->access->policy()->lockActor($actor, ConversationOperationEnum::Create);

            $conversationId = $this->store->storeConversation($actor->participantType, $actor->participantId, $title, $id);
            $publicId = (string) Str::uuid7();
            $now = now('UTC');
            $connection->table(ConversationContext::TABLE)->insert([
                'public_id' => $publicId,
                'conversation_id' => $conversationId,
                'organisation_id' => $actor->organisationId,
                'metadata' => '{}',
                'schema_version' => ConversationContext::SCHEMA_VERSION,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($connection, new ConversationChangedEvent(ConversationActionEnum::Created, $publicId, $actor->organisationId));

            return $conversationId;
        });
    }

    /** @param class-string<Agent> $agent */
    public function storeUserMessage(string $conversationId, ?string $participantType, string|int|null $participantId, string $agent, UserMessage $message): string
    {
        return $this->write($this->authorizeParticipant($participantType, $participantId), $conversationId, ConversationOperationEnum::Write,
            fn (): string => $this->store->storeUserMessage($conversationId, $participantType, $participantId, $agent, $message));
    }

    public function storeAssistantMessage(string $conversationId, ?string $participantType, string|int|null $participantId, AgentPrompt $prompt, AgentResponse $response, ?Throwable $exception = null): ?string
    {
        // The SDK records the exception text in message metadata. Keep the failed status without provider secrets.
        $failure = $exception === null ? null : new RuntimeException('The assistant turn failed.');

        return $this->write($this->authorizeParticipant($participantType, $participantId), $conversationId, ConversationOperationEnum::Write, function () use ($conversationId, $participantType, $participantId, $prompt, $response, $failure): ?string {
            $messageId = $this->store->storeAssistantMessage($conversationId, $participantType, $participantId, $prompt, $response, $failure);
            $status = match (true) {
                $failure !== null => ConversationStatusEnum::Failed,
                $response->hasPendingApprovals() => ConversationStatusEnum::Paused,
                default => ConversationStatusEnum::Completed,
            };

            if ($messageId !== null) {
                $this->record($conversationId, ConversationActionEnum::Turn, $status);
            }

            return $messageId;
        });
    }

    /** @return Collection<int, Message> */
    public function getLatestConversationMessages(string $conversationId, int $limit): Collection
    {
        $this->access->authorizeStored($this->access->authorizeActor(), $conversationId);

        return $this->store->getLatestConversationMessages($conversationId, $limit);
    }

    /** @return CursorPaginator<int, StoredMessage> */
    public function paginateConversationMessages(string $conversationId, int $perPage = 15, string $cursorName = 'cursor', Cursor|string|null $cursor = null): CursorPaginator
    {
        $this->access->authorizeStored($this->access->authorizeActor(), $conversationId);

        return $this->store->paginateConversationMessages($conversationId, $perPage, $cursorName, $cursor);
    }

    /** @return list<PendingApproval> */
    public function pendingApprovalsFor(string $conversationId): array
    {
        $this->access->authorizeStored($this->access->authorizeActor(), $conversationId);

        return $this->store->pendingApprovalsFor($conversationId);
    }

    /** @param array<int, ToolResult> $toolResults */
    public function storeApprovalResults(string $conversationId, array $toolResults): void
    {
        $this->write($this->access->authorizeActor(), $conversationId, ConversationOperationEnum::Approve, function () use ($conversationId, $toolResults): void {
            $this->store->storeApprovalResults($conversationId, $toolResults);

            if ($toolResults !== []) {
                $this->record($conversationId, ConversationActionEnum::Approval);
            }
        });
    }

    private function record(string $conversationId, ConversationActionEnum $action, ConversationStatusEnum $status = ConversationStatusEnum::Succeeded): void
    {
        $context = ConversationContext::query()->useWritePdo()->where('conversation_id', $conversationId)->firstOrFail();
        $this->audit->record($this->connection(), new ConversationChangedEvent($action, $context->public_id, $context->organisation_id, $status));
    }

    private function authorizeParticipant(?string $participantType, string|int|null $participantId): ConversationActorData
    {
        $actor = $this->access->authorizeActor();

        if (! $actor->matches($participantType, $participantId)) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }

        return $actor;
    }

    /**
     * The SDK messages have no FK. Lock the owner and parent before writing to serialize with erasure.
     *
     * @template Result
     *
     * @param  Closure(): Result  $write
     * @return Result
     */
    private function write(ConversationActorData $actor, string $conversationId, ConversationOperationEnum $operation, Closure $write): mixed
    {
        return $this->connection()->transaction(function () use ($actor, $conversationId, $operation, $write): mixed {
            $this->access->authorizeStored($actor, $conversationId, $operation);

            return $write();
        });
    }

    private function connection(): Connection
    {
        return DB::connection((new ConversationContext)->getConnectionName());
    }
}
