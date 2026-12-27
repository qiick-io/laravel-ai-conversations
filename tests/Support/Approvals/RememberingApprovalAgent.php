<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Tests\Support\Approvals;

use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;

/** Remembers conversations through the SDK trait. */
final class RememberingApprovalAgent implements Agent, Conversational, HasTools
{
    use Promptable, RemembersConversations;

    public function instructions(): string
    {
        return 'Use the tool.';
    }

    /** @return list<CountingApprovalTool> */
    public function tools(): iterable
    {
        return [new CountingApprovalTool];
    }
}
