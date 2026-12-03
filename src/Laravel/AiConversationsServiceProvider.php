<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Laravel;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Storage\DatabaseConversationStore;
use Qiick\AiConversations\Console\Commands\CheckConversationsCommand;
use Qiick\AiConversations\Console\Commands\PruneConversationsCommand;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\AiConversations\Policies\AccessConversationPolicy;
use Qiick\AiConversations\Services\ConversationAccessService;
use Qiick\AiConversations\Services\ConversationAuditService;
use Qiick\AiConversations\Storage\OrganisationConversationStoreService;

/** @api Registers the database-backed SDK decorator and package lifecycle. */
final class AiConversationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/ai-conversations.php', 'ai-conversations');
        $this->app->bindIf(ConversationPolicyContract::class, AccessConversationPolicy::class);
        $this->app->extend(ConversationStore::class, static fn (DatabaseConversationStore $store, Application $application): ConversationStore => new OrganisationConversationStoreService(
            $store,
            $application->make(ConversationAccessService::class),
            $application->make(ConversationAuditService::class),
        ));
    }

    public function boot(): void
    {
        if (config()->boolean('ai-conversations.migrations_load')) {
            $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([CheckConversationsCommand::class, PruneConversationsCommand::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                if (config()->boolean('ai-conversations.schedule_prune') && config('ai-conversations.retention_days') !== null) {
                    $schedule->command('ai-conversations:prune')->daily()->onOneServer()->withoutOverlapping();
                }
            });
            $this->publishes([__DIR__.'/../../config/ai-conversations.php' => config_path('ai-conversations.php')], 'ai-conversations-config');
            $this->publishesMigrations([__DIR__.'/../../database/migrations' => database_path('migrations')], 'ai-conversations-migrations');
        }
    }
}
