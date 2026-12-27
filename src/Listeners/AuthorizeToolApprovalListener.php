<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Listeners;

use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Events\PromptingAgent;
use Qiick\AiConversations\Enums\ConversationOperationEnum;
use Qiick\AiConversations\Services\ConversationAccessService;
use Qiick\AiConversations\Services\ConversationLifecycleService;

/**
 * @internal The SDK runs approved tools before it stores their results, so the
 * approval write check would come too late. The SDK dispatches this event before
 * it resumes, and an exception here stops the resume before any tool runs.
 */
final readonly class AuthorizeToolApprovalListener
{
    public function __construct(
        private ConversationAccessService $access,
        private ConversationLifecycleService $lifecycle,
    ) {}

    public function handle(PromptingAgent $event): void
    {
        $agent = $event->prompt->agent;

        if (! $event->prompt->hasApprovalDecisions()
            || ! in_array(RemembersConversations::class, class_uses_recursive($agent), true)) {
            return;
        }

        /** @var string|null $conversationId */
        $conversationId = $agent->currentConversation(); // @phpstan-ignore method.notFound (guarded by the trait check above)

        if ($conversationId === null) {
            return;
        }

        $this->lifecycle->connection()->transaction(fn () => $this->access->authorizeStored(
            $this->access->authorizeActor(), $conversationId, ConversationOperationEnum::Approve,
        ));
    }
}
