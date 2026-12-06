<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Data;

use InvalidArgumentException;
use Laravel\Ai\Models\Conversation;
use Qiick\AiConversations\Services\ConversationAccessService;

/** @api Verified scope supplied by a policy adapter for this operation. */
final readonly class ConversationActorData
{
    public string $organisationId;

    public function __construct(
        public string $participantType,
        public string|int $participantId,
        string|int $organisationId,
    ) {
        if (! is_string($organisationId) || ! ConversationAccessService::isCanonicalUuid($organisationId)) {
            throw new InvalidArgumentException('The organisation ID must be a lowercase UUID.');
        }

        if (! ctype_digit((string) $participantId)) {
            throw new InvalidArgumentException('The conversation participant key must be numeric.');
        }

        $this->organisationId = $organisationId;
    }

    public static function forParticipant(object $participant, string|int $organisationId): self
    {
        return new self(Conversation::participantType($participant), Conversation::participantKey($participant), $organisationId);
    }

    public function matches(?string $participantType, string|int|null $participantId): bool
    {
        return $this->participantType === $participantType
            && (string) $this->participantId === (string) $participantId;
    }
}
