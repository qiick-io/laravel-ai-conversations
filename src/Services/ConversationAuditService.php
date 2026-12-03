<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Qiick\AiConversations\Events\ConversationChangedEvent;

/** @internal Publishes lifecycle events and writes only public identifiers to the application log. */
final class ConversationAuditService
{
    public function record(Connection $connection, ConversationChangedEvent $event): void
    {
        $connection->afterCommit(function () use ($event): void {
            Log::info('ai.conversation.'.$event->action, [
                'surface' => 'ai.conversations',
                'status' => $event->status,
                'public_id' => $event->publicId,
                'organisation_id' => $event->organisationId,
            ]);
            Event::dispatch($event);
        });
    }
}
