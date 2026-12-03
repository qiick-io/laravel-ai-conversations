<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Data;

use Laravel\Ai\Models\Conversation;

/** @api Verified scope supplied by a policy adapter for this operation. */
final readonly class ConversationActorData
{
    public function __construct(
        public string $participantType,
        public string|int $participantId,
        public string $organisationId,
    ) {}

    public static function forParticipant(object $participant, string $organisationId): self
    {
        return new self(Conversation::participantType($participant), Conversation::participantKey($participant), $organisationId);
    }

    public function matches(?string $participantType, string|int|null $participantId): bool
    {
        return $this->participantType === $participantType
            && (string) $this->participantId === (string) $participantId;
    }
}
