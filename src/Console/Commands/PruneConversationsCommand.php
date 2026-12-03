<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Laravel\Ai\Models\Conversation;
use Qiick\AiConversations\Services\ConversationLifecycleService;

/** @internal */
final class PruneConversationsCommand extends Command
{
    protected $signature = 'ai-conversations:prune {--dry-run : Count expired histories without deleting them}';

    protected $description = 'Prune expired AI conversations and legacy orphan messages';

    private const int BATCH_SIZE = 250;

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

        $isDryRun = $this->option('dry-run') === true;
        $count = $this->prune($lifecycle, $days, $isDryRun);
        $this->info(($isDryRun ? 'Would prune ' : 'Pruned ').$count.' conversations or orphan messages.');

        return self::SUCCESS;
    }

    private function prune(ConversationLifecycleService $lifecycle, int $retentionDays, bool $isDryRun): int
    {
        $cutoff = now()->subDays($retentionDays);
        $expired = Conversation::query()->useWritePdo()->where('updated_at', '<', $cutoff);
        $orphanMessages = $lifecycle->orphanMessages()->where('updated_at', '<', $cutoff);

        if ($isDryRun) {
            return $expired->count() + $orphanMessages->count();
        }

        $deleted = 0;
        $expired->select('id')->chunkById(self::BATCH_SIZE, function (Collection $conversations) use ($lifecycle, $expired, &$deleted): void {
            $deleted += $lifecycle->connection()->transaction(
                fn (): int => $lifecycle->remove((clone $expired)->whereKey($conversations->modelKeys()), 'pruned')['conversations'],
            );
        });
        $orphanMessages->select('id')->chunkById(self::BATCH_SIZE, function (Collection $messages) use ($orphanMessages, &$deleted): void {
            $deleted += (clone $orphanMessages)->whereKey($messages->modelKeys())->toBase()->delete();
        });

        return $deleted;
    }
}
