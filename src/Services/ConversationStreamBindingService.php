<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Services;

/**
 * @internal Hands the conversation a wrapped stream continues to the approval check of that same SDK invocation.
 *
 * The SDK captures a stream's history and approval target when stream() is called,
 * but dispatches StreamingAgent only when iteration starts. The agent can change in
 * between, so the check uses the conversation the SDK captured, not the agent.
 */
final class ConversationStreamBindingService
{
    /** @var array<string, string|null> Conversation per SDK invocation ID; null for a stream that continues no stored conversation. */
    private array $conversations = [];

    public function bind(string $invocationId, ?string $conversationId): void
    {
        $this->conversations[$invocationId] = $conversationId;
    }

    public function release(string $invocationId): void
    {
        unset($this->conversations[$invocationId]);
    }

    public function isBound(string $invocationId): bool
    {
        return array_key_exists($invocationId, $this->conversations);
    }

    public function conversationId(string $invocationId): ?string
    {
        return $this->conversations[$invocationId] ?? null;
    }
}
