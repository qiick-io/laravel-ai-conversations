<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Contracts;

use Illuminate\Auth\Access\AuthorizationException;
use Qiick\AiConversations\Data\ConversationActorData;
use Qiick\AiConversations\Enums\ConversationOperationEnum;

/** @api Resolves a live owner and their trusted, active organisation. */
interface ConversationPolicyContract
{
    public function actor(): ?ConversationActorData;

    /**
     * Recheck the actor under the host's account lock before writing. Run on the SDK
     * transaction and share the lock with account deactivation or erasure. The
     * public conversation ID is null for creation.
     *
     * @throws AuthorizationException
     */
    public function lockActor(ConversationActorData $actor, ConversationOperationEnum $operation, ?string $conversationPublicId = null): void;
}
