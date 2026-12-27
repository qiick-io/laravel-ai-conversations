<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Responses;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Traversable;

/** @internal Keeps the policy and lease active for initial streaming and replay. */
final class GuardedConversationStreamResponse extends StreamableAgentResponse
{
    /** The ID the SDK stored the conversation under, known only once the first iteration completed. */
    private ?string $storedConversationId = null;

    /**
     * @param  Closure(?string): ?Lock  $acquire  Receives the stored conversation ID, null before the SDK stored a new conversation.
     * @param  Closure(): void  $settle  Runs once the SDK has started the stream and when iteration ends.
     */
    public function __construct(StreamableAgentResponse $stream, private readonly Closure $acquire, private readonly Closure $settle, ?Closure $before)
    {
        parent::__construct($stream->invocationId, static function () use ($stream, $before): iterable {
            $before?->__invoke();

            yield from $stream;
        }, new Meta);
        $this->withinConversation($stream->conversationId, $stream->conversationUser);
        $stream->then(function (StreamedAgentResponse $response): StreamableAgentResponse {
            $this->storedConversationId = $response->conversationId;

            return $this->adoptStateFrom($response);
        });
    }

    /** @return Traversable<mixed, mixed> */
    public function getIterator(): Traversable
    {
        $lock = ($this->acquire)($this->storedConversationId);

        try {
            foreach (parent::getIterator() as $key => $event) {
                ($this->settle)();

                yield $key => $event;
            }
        } finally {
            ($this->settle)();
            $lock?->release();
        }
    }
}
