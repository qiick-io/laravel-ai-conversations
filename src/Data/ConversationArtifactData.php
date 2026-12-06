<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Data;

/** @api Captures the keys a host needs to clean artifacts after the context is gone. */
final readonly class ConversationArtifactData
{
    public function __construct(
        public string $conversationId,
        public ?string $conversationPublicId,
        public ?string $organisationId,
    ) {}
}
