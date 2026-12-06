<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Testing;

use Illuminate\Auth\Access\AuthorizationException;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\AiConversations\Data\ConversationActorData;
use Qiick\AiConversations\Enums\ConversationOperationEnum;

/** @api Supplies an explicit verified actor in host tests. */
final class FakeConversationPolicy implements ConversationPolicyContract
{
    public ?ConversationActorData $current = null;

    public function actor(): ?ConversationActorData
    {
        return $this->current;
    }

    public function lockActor(ConversationActorData $actor, ConversationOperationEnum $operation, ?string $conversationPublicId = null): void
    {
        if ($this->current != $actor) {
            throw new AuthorizationException;
        }
    }
}
