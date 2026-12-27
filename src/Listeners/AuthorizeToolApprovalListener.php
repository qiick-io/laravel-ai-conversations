<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Listeners;

use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StreamingAgent;
use Laravel\Ai\Middleware\RememberConversation;
use Qiick\AiConversations\Enums\ConversationOperationEnum;
use Qiick\AiConversations\Services\ConversationAccessService;
use Qiick\AiConversations\Services\ConversationLifecycleService;
use Qiick\AiConversations\Services\ConversationStreamBindingService;

/**
 * @internal The SDK runs approved tools before it stores their results, so the
 * approval write check would come too late. An exception here stops the resume
 * before any tool runs.
 *
 * prompt() dispatches PromptingAgent in the step that reads the history, so the
 * agent's conversation is the one the SDK resumes. stream() reads the history
 * when it is called but dispatches StreamingAgent only when iteration starts, so a
 * streamed resume uses the conversation that ConversationTurnService::wrapStream()
 * took from the SDK, and an unwrapped streamed resume is refused.
 */
final readonly class AuthorizeToolApprovalListener
{
    public function __construct(
        private ConversationAccessService $access,
        private ConversationLifecycleService $lifecycle,
        private ConversationStreamBindingService $streams,
    ) {}

    public function handle(PromptingAgent $event): void
    {
        /** @var Agent&RemembersConversations $agent */
        $agent = $event->prompt->agent;

        if (! $event->prompt->hasApprovalDecisions() || ! RememberConversation::appliesTo($agent)) {
            return;
        }

        // A binding counts only for the SDK invocation of the stream that wrapStream() received.
        if ($event instanceof StreamingAgent && ! $this->streams->isBound($event->invocationId)) {
            throw new AuthorizationException('Wrap a streamed tool approval in ConversationTurnService::wrapStream().');
        }

        $conversationId = $event instanceof StreamingAgent ? $this->streams->conversationId($event->invocationId) : $agent->currentConversation();

        // A resume needs a stored conversation to approve in; without one there is nothing to authorize.
        if ($conversationId === null) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }

        $this->lifecycle->connection()->transaction(fn () => $this->access->authorizeStored(
            $this->access->authorizeActor(), $conversationId, ConversationOperationEnum::Approve,
        ));
    }
}
