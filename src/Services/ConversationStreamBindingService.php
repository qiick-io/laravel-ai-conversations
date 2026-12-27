<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Services;

/**
 * @internal Hands the conversation a wrapped stream continues to the approval check.
 *
 * The SDK captures a stream's history and approval target when stream() is called,
 * but dispatches StreamingAgent only when iteration starts. The agent can change in
 * between, so the check uses the conversation the SDK captured, not the agent.
 */
final class ConversationStreamBindingService
{
    /** @var array{0: ?string}|null The bound conversation in a list, so that a new conversation (null) differs from no binding. */
    private ?array $binding = null;

    public function bind(?string $conversationId): void
    {
        $this->binding = [$conversationId];
    }

    public function clear(): void
    {
        $this->binding = null;
    }

    public function isBound(): bool
    {
        return $this->binding !== null;
    }

    public function conversationId(): ?string
    {
        return $this->binding[0] ?? null;
    }
}
