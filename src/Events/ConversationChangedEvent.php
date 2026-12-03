<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Events;

/** @api Identifies a committed conversation lifecycle change for the application's audit sink. */
final readonly class ConversationChangedEvent
{
    /**
     * @param  'created'|'deleted'|'pruned'|'turn'  $action
     * @param  'succeeded'|'completed'|'paused'|'failed'  $status
     */
    public function __construct(
        public string $action,
        public string $publicId,
        public string $organisationId,
        public string $status = 'succeeded',
    ) {}
}
