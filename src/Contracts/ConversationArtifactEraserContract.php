<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Contracts;

use Qiick\AiConversations\Data\ConversationArtifactData;

/** @api Removes host-managed artifacts after the conversation deletion commits. */
interface ConversationArtifactEraserContract
{
    /** @param list<ConversationArtifactData> $conversations */
    public function forget(array $conversations): void;
}
