<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Laravel;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StreamingAgent;
use Laravel\Ai\Storage\DatabaseConversationStore;
use LogicException;
use Qiick\AiConversations\Console\Commands\CheckConversationsCommand;
use Qiick\AiConversations\Console\Commands\PruneConversationsCommand;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\AiConversations\Listeners\AuthorizeToolApprovalListener;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Policies\AccessConversationPolicy;
use Qiick\AiConversations\Services\ConversationAccessService;
use Qiick\AiConversations\Services\ConversationAuditService;
use Qiick\AiConversations\Services\ConversationConfigurationService;
use Qiick\AiConversations\Services\ConversationStreamBindingService;
use Qiick\AiConversations\Storage\OrganisationConversationStore;
use Qiick\AiConversations\Storage\UtcDatabaseConversationStore;

/** @api Registers the database-backed SDK decorator and package lifecycle. */
final class AiConversationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/ai-conversations.php', 'ai-conversations');
        $this->app->bindIf(ConversationPolicyContract::class, AccessConversationPolicy::class);
        $this->app->scoped(ConversationStreamBindingService::class);
        $this->app->extend(ConversationStore::class, static function (mixed $store, Application $application): ConversationStore {
            if (! is_object($store) || $store::class !== DatabaseConversationStore::class) {
                throw new LogicException('AI Conversations requires the stock Laravel AI SDK DatabaseConversationStore binding.');
            }

            return new OrganisationConversationStore(
                new UtcDatabaseConversationStore((new ConversationContext)->getConnectionName()),
                $application->make(ConversationAccessService::class),
                $application->make(ConversationAuditService::class),
            );
        });
    }

    public function boot(): void
    {
        $configuration = $this->app->make(ConversationConfigurationService::class);
        $this->app->booted(static function () use ($configuration): void {
            // Host providers may register morph aliases in boot().
            $errors = $configuration->errors();

            if ($errors !== []) {
                throw new InvalidArgumentException(implode(' ', $errors));
            }
        });

        // Laravel matches listeners by exact class, so the streaming subclass needs its own entry.
        $this->app->make(Dispatcher::class)->listen([PromptingAgent::class, StreamingAgent::class], AuthorizeToolApprovalListener::class);

        if ($configuration->shouldLoadMigrations()) {
            $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([CheckConversationsCommand::class, PruneConversationsCommand::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule) use ($configuration): void {
                if ($configuration->shouldScheduleRetention() && $configuration->retentionDays() !== null) {
                    $schedule->command('ai-conversations:prune-conversations')->daily()->onOneServer()->withoutOverlapping();
                }
            });
            $this->publishes([__DIR__.'/../../config/ai-conversations.php' => config_path('ai-conversations.php')], 'ai-conversations-config');
            $this->publishesMigrations([__DIR__.'/../../database/migrations' => database_path('migrations')], 'ai-conversations-migrations');
        }
    }
}
