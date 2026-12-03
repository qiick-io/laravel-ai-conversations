<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Contracts;

/** @api Removes host-managed artifacts keyed by the SDK conversation ID after a deletion commits. */
interface ConversationArtifactEraserContract
{
    /** @param list<string> $conversationIds */
    public function forget(array $conversationIds): void;
}
