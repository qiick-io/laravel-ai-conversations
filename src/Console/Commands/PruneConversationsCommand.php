<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Console\Commands;

use Illuminate\Console\Command;
use Qiick\AiConversations\Services\ConversationLifecycleService;

/** @internal */
final class PruneConversationsCommand extends Command
{
    protected $signature = 'ai-conversations:prune {--dry-run : Count expired histories without deleting them}';

    protected $description = 'Prune expired AI conversations and legacy orphan messages';

    public function handle(ConversationLifecycleService $lifecycle): int
    {
        $configuredDays = config('ai-conversations.retention_days');

        if ($configuredDays === null) {
            $this->info('Conversation retention is disabled.');

            return self::SUCCESS;
        }

        if ((! is_int($configuredDays) && ! is_string($configuredDays))
            || ($days = filter_var($configuredDays, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) === false) {
            $this->error('Set AI_CONVERSATIONS_RETENTION_DAYS to a positive integer or null.');

            return self::FAILURE;
        }

        $isDryRun = (bool) $this->option('dry-run');
        // The lifecycle service uses chunkById for both histories and orphan rows.
        $count = $lifecycle->prune($days, $isDryRun);
        $this->info(($isDryRun ? 'Would prune ' : 'Pruned ').$count.' conversations or orphan messages.');

        return self::SUCCESS;
    }
}
