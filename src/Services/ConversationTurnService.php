<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Services;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\Lock;
use InvalidArgumentException;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Qiick\AiConversations\Exceptions\ConversationTurnConflictException;
use Qiick\AiConversations\Responses\GuardedConversationStreamResponse;
use Throwable;

/** @api Serializes complete turns, including approval decisions, on an existing conversation. */
final readonly class ConversationTurnService
{
    public function __construct(
        private ConversationAccessService $access,
        private ConversationConfigurationService $configuration,
        private ConversationStreamBindingService $streams,
    ) {}

    /**
     * Pass the SDK conversation ID after resolving any public ID. The lease must outlive
     * the provider, tool and persistence timeouts. Queue handlers must rebuild the policy scope first.
     *
     * @template Result
     *
     * @param  Closure(): Result  $turn
     * @return Result
     */
    public function run(object $participant, ?string $conversationId, int $leaseSeconds, Closure $turn): mixed
    {
        $lock = $this->acquire($participant, $conversationId, $leaseSeconds);

        try {
            return $turn();
        } finally {
            $lock?->release();
        }
    }

    /**
     * Keep the lease through iteration, including callbacks where the SDK stores its response.
     * The stream must come from the SDK for this conversation: the guard follows the
     * conversation the SDK captured when stream() was called and refuses another one.
     */
    public function wrapStream(object $participant, ?string $conversationId, int $leaseSeconds, StreamableAgentResponse $stream, ?Closure $before = null): StreamableAgentResponse
    {
        $captured = $stream->conversationId;

        if ($conversationId !== null && $captured !== null && $captured !== $conversationId) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }

        // For a new conversation the SDK surfaces a provisional ID that is not stored yet.
        $continued = $conversationId ?? (Conversation::query()->useWritePdo()->whereKey($captured)->exists() ? $captured : null);
        $boundOrganisationId = null;

        return new GuardedConversationStreamResponse($stream, function (?string $storedConversationId) use ($participant, $continued, $leaseSeconds, $stream, &$boundOrganisationId): ?Lock {
            $organisationId = $this->access->authorizeActor()->organisationId;

            // Replay stays with the organisation of the first iteration, also before a new conversation is stored.
            if ($boundOrganisationId !== null && $boundOrganisationId !== $organisationId) {
                throw new AuthorizationException('The assistant conversation is unavailable.');
            }

            $boundOrganisationId = $organisationId;
            $lock = $this->acquire($participant, $continued ?? $storedConversationId, $leaseSeconds);
            $this->streams->bind($stream->invocationId, $continued);

            return $lock;
        }, fn () => $this->streams->release($stream->invocationId), $before);
    }

    private function acquire(object $participant, ?string $conversationId, int $leaseSeconds): ?Lock
    {
        $actor = $this->access->authorizeActor();

        if (! $actor->matches(Conversation::participantType($participant), Conversation::participantKey($participant))) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }

        if ($conversationId === null) {
            return null;
        }

        if ($leaseSeconds < 1) {
            throw new InvalidArgumentException('The conversation turn lease must be positive.');
        }

        $this->access->authorizeStored($actor, $conversationId);
        $lock = $this->configuration->lockStore()->lock('ai-conversations:v1:turn:'.$conversationId, $leaseSeconds);

        if (! $lock->get()) {
            throw new ConversationTurnConflictException;
        }

        try {
            // Access may have changed between the first authorization and acquisition.
            $this->access->authorizeStored($this->access->authorizeActor(), $conversationId);
        } catch (Throwable $exception) {
            $lock->release();

            throw $exception;
        }

        return $lock;
    }
}
