<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Enums;

/** @api Describes the outcome of an audited conversation operation. */
enum ConversationStatusEnum: string
{
    case Succeeded = 'succeeded';
    case Completed = 'completed';
    case Paused = 'paused';
    case Failed = 'failed';
}
