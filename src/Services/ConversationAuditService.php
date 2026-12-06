<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Services;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Qiick\AiConversations\Events\ConversationChangedEvent;
use RuntimeException;
use Throwable;

/** @internal Publishes lifecycle events and writes only public identifiers to the application log. */
final class ConversationAuditService
{
    public function record(Connection $connection, ConversationChangedEvent $event): void
    {
        $requestId = Context::get('request_id');
        $this->afterCommit($connection, 'write the change log', function () use ($event, $requestId): void {
            Log::info('ai.conversation.'.$event->action->value, [
                'package' => 'qiick/laravel-ai-conversations',
                'request_id' => is_string($requestId) ? $requestId : null,
                'surface' => 'ai.conversations',
                'status' => $event->status->value,
                'public_id' => $event->conversationPublicId,
                'organisation_id' => $event->organisationId,
            ]);
        });
        $this->afterCommit($connection, 'dispatch the change event', static fn () => Event::dispatch($event));
    }

    /** A host callback runs after the transaction is durable and cannot undo it. */
    public function afterCommit(Connection $connection, string $operation, Closure $callback): void
    {
        $connection->afterCommit(static function () use ($operation, $callback): void {
            try {
                $callback();
            } catch (Throwable $exception) {
                try {
                    // Host exception messages can contain conversation content or credentials.
                    report(new RuntimeException(sprintf('Could not %s after AI Conversations committed (%s).', $operation, $exception::class)));
                } catch (Throwable) {
                    // A broken reporting backend cannot change the committed result either.
                }
            }
        });
    }
}
