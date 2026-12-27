<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Tests\Support\Approvals;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/** A tool that needs approval and counts how often the SDK really ran it. */
final class CountingApprovalTool implements Approvable, Tool
{
    use InteractsWithApprovals;

    public static int $runs = 0;

    public function name(): string
    {
        return 'counting_tool';
    }

    public function description(): string
    {
        return 'Counts its runs.';
    }

    public function handle(Request $request): string
    {
        self::$runs++;

        return 'ran';
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
