<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;

/** @internal Keeps the subject selectors and trust boundary shared by export and erasure. */
final readonly class ConversationSubjectService
{
    public function __construct(
        private ConversationAccessService $access,
        private ConversationConfigurationService $configuration,
    ) {}

    /** @param list<mixed> $publicIds */
    public function validate(string $userId, string $userPublicId, array $publicIds, ?string $organisationId): void
    {
        if (! ctype_digit($userId)) {
            throw new InvalidArgumentException('The subject key must be numeric.');
        }

        foreach ([$userPublicId, ...$publicIds] as $publicId) {
            if (! is_string($publicId) || ! Str::isUuid($publicId)) {
                throw new InvalidArgumentException('Every public ID must be a UUID.');
            }
        }

        if ($organisationId !== null && ! Str::isUuid($organisationId)) {
            throw new InvalidArgumentException('The organisation ID must be a UUID.');
        }
    }

    /** @return Builder<Conversation> */
    public function conversations(string $userId, ?string $organisationId): Builder
    {
        $conversations = $this->access->ownedBy($this->configuration->participantType(), $userId);

        return $organisationId === null ? $conversations
            : $conversations->whereIn('id', $this->access->organisationConversationIds(strtolower($organisationId), isInteractive: false));
    }

    /** @return Builder<ConversationMessage> */
    public function messages(string $userId, ?string $organisationId): Builder
    {
        $messages = ConversationMessage::query()->useWritePdo()
            ->where('participant_type', $this->configuration->participantType())->where('participant_id', $userId);

        return $organisationId === null ? $messages
            : $messages->whereIn('conversation_id', $this->access->organisationConversationIds(strtolower($organisationId), isInteractive: false));
    }
}
