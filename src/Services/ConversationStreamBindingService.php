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
    private bool $isBound;

    private ?string $conversationId;

    public function __construct()
    {
        $this->clear();
    }

    public function bind(?string $conversationId): void
    {
        $this->isBound = true;
        $this->conversationId = $conversationId;
    }

    public function clear(): void
    {
        $this->isBound = false;
        $this->conversationId = null;
    }

    public function isBound(): bool
    {
        return $this->isBound;
    }

    public function conversationId(): ?string
    {
        return $this->conversationId;
    }
}
