<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use Laravel\Ai\Models\Conversation;
use Qiick\AiConversations\Enums\ConversationActionEnum;
use Qiick\AiConversations\Services\ConversationConfigurationService;
use Qiick\AiConversations\Services\ConversationLifecycleService;

/** @internal */
final class PruneConversationsCommand extends Command
{
    protected $signature = 'ai-conversations:prune-conversations {--dry-run : Count expired histories without deleting them}';

    protected $description = 'Prune expired AI conversations and legacy orphan messages';

    public function handle(ConversationLifecycleService $lifecycle, ConversationConfigurationService $configuration): int
    {
        try {
            $days = $configuration->retentionDays();
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($days === null) {
            $this->info('Conversation retention is disabled.');

            return self::SUCCESS;
        }

        $isDryRun = $this->option('dry-run') === true;
        $count = $this->prune($lifecycle, $days, $isDryRun);
        $this->info(($isDryRun ? 'Would prune ' : 'Pruned ').$count.' conversations or orphan messages.');

        return self::SUCCESS;
    }

    private function prune(ConversationLifecycleService $lifecycle, int $retentionDays, bool $isDryRun): int
    {
        $cutoff = now('UTC')->subDays($retentionDays);
        $expired = Conversation::query()->useWritePdo()->where('updated_at', '<', $cutoff);
        $orphanMessages = $lifecycle->orphanMessages()->where('updated_at', '<', $cutoff);

        if ($isDryRun) {
            return $expired->count() + $orphanMessages->count();
        }

        $deleted = 0;
        $expired->select('id')->chunkById(ConversationLifecycleService::BATCH_SIZE, function (Collection $conversations) use ($lifecycle, $expired, &$deleted): void {
            $deleted += $lifecycle->connection()->transaction(
                fn (): int => $lifecycle->removeAndNotify((clone $expired)->whereKey($conversations->modelKeys()), ConversationActionEnum::Pruned),
            );
        });
        $orphanMessages->select('id')->chunkById(ConversationLifecycleService::BATCH_SIZE, function (Collection $messages) use ($orphanMessages, &$deleted): void {
            $deleted += (clone $orphanMessages)->whereKey($messages->modelKeys())->toBase()->delete();
        });

        return $deleted;
    }
}
