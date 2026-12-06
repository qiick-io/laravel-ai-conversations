<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** @api Signals a held turn lease to job handlers and renders as HTTP 409 in Laravel. */
final class ConversationTurnConflictException extends ConflictHttpException
{
    public function __construct()
    {
        parent::__construct('An assistant turn is already running.');
    }
}
