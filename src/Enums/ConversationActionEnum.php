<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Enums;

/** @api Identifies a committed change for the audit sink. */
enum ConversationActionEnum: string
{
    case Created = 'created';
    case Deleted = 'deleted';
    case Pruned = 'pruned';
    case Turn = 'turn';
    case Approval = 'approval';
}
