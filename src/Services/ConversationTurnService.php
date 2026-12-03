<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Services;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Laravel\Ai\Models\Conversation;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** @api Serializes complete turns, including approval decisions, on an existing conversation. */
final readonly class ConversationTurnService
{
    public function __construct(private ConversationAccessService $access) {}

    /**
     * Pass the SDK conversation ID after resolving any public ID. The lease must outlive
     * the provider, tool and persistence timeouts. Queue handlers must rebuild the policy scope first.
     *
     * @template Result
     *
     * @param  Closure(): Result  $turn
     * @return Result
     */
    public function run(object $participant, ?string $conversationId, int $leaseSeconds, Closure $turn): mixed
    {
        $actor = $this->access->authorizeActor();

        if (! $actor->matches(Conversation::participantType($participant), Conversation::participantKey($participant))) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }

        if ($conversationId === null) {
            return $turn();
        }

        if ($leaseSeconds < 1) {
            throw new InvalidArgumentException('The conversation turn lease must be positive.');
        }

        $this->access->authorizeStored($actor, $conversationId);
        $lock = Cache::lock('assistant-turn:'.$conversationId, $leaseSeconds);

        if (! $lock->get()) {
            throw new ConflictHttpException('An assistant turn is already running.');
        }

        try {
            // Access may have changed between the first authorization and acquisition.
            $this->access->authorizeStored($this->access->authorizeActor(), $conversationId);

            return $turn();
        } finally {
            $lock->release();
        }
    }
}
