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
    /** @param Closure(): ?Lock $acquire */
    public function __construct(StreamableAgentResponse $stream, private readonly Closure $acquire, ?Closure $before)
    {
        parent::__construct($stream->invocationId, static function () use ($stream, $before): iterable {
            $before?->__invoke();

            yield from $stream;
        }, new Meta);
        $this->withinConversation($stream->conversationId, $stream->conversationUser);
        $stream->then(fn (StreamedAgentResponse $response): StreamableAgentResponse => $this->adoptStateFrom($response));
    }

    /** @return Traversable<mixed, mixed> */
    public function getIterator(): Traversable
    {
        $lock = ($this->acquire)();

        try {
            yield from parent::getIterator();
        } finally {
            $lock?->release();
        }
    }
}
