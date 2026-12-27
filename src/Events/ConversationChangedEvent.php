<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Events;

use Qiick\AiConversations\Enums\ConversationActionEnum;
use Qiick\AiConversations\Enums\ConversationStatusEnum;

/** @api Identifies a committed conversation lifecycle change for the application's audit sink. */
final readonly class ConversationChangedEvent
{
    public function __construct(
        public ConversationActionEnum $action,
        public string $conversationPublicId,
        public string $organisationId,
        public ConversationStatusEnum $status = ConversationStatusEnum::Succeeded,
    ) {}
}
