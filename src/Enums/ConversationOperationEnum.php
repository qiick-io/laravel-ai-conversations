<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Enums;

/** @api Distinguishes writes a host can authorize under its account lock. */
enum ConversationOperationEnum: string
{
    case Create = 'create';
    case Write = 'write';
    case Delete = 'delete';
    case Approve = 'approve';
}
