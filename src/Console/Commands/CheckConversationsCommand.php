<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Console\Commands;

use Illuminate\Console\Command;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Services\ConversationLifecycleService;

/** @internal */
final class CheckConversationsCommand extends Command
{
    protected $signature = 'ai-conversations:check';

    protected $description = 'Check that the configured AI conversation tables are available';

    public function handle(ConversationLifecycleService $lifecycle): int
    {
        $schema = $lifecycle->connection()->getSchemaBuilder();

        foreach ([(new Conversation)->getTable(), (new ConversationMessage)->getTable(), ConversationContext::TABLE] as $table) {
            if (! $schema->hasTable($table)) {
                $this->error('Missing AI conversation table: '.$table);

                return self::FAILURE;
            }
        }

        $this->info('AI conversation tables are available.');

        return self::SUCCESS;
    }
}
