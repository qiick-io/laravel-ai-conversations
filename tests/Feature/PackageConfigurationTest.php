<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Schema;
use Qiick\AiConversations\Laravel\AiConversationsServiceProvider;
use Qiick\AiConversations\Models\ConversationContext;

it('checks the SDK and package tables and reports a missing context migration', function (): void {
    $this->artisan('ai-conversations:check')->expectsOutput('AI conversation tables are available.')->assertSuccessful();

    Schema::drop(ConversationContext::TABLE);
    $this->artisan('ai-conversations:check')->expectsOutput('Missing AI conversation table: '.ConversationContext::TABLE)->assertFailed();
});

it('does not register the package migration when it is disabled', function (): void {
    config(['ai-conversations.migrations_load' => false]);
    $migrator = new Migrator($this->app->make('migration.repository'), $this->app->make('db'), $this->app->make('files'));
    $this->app->instance('migrator', $migrator);
    (new AiConversationsServiceProvider($this->app))->boot();

    expect($migrator->paths())->toBe([]);
});

it('schedules the retention command daily on one server when retention is configured', function (): void {
    config(['ai-conversations.retention_days' => 90]);
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains($event->command ?? '', 'ai-conversations:prune'));

    expect($event?->expression)->toBe('0 0 * * *')
        ->and($event?->onOneServer)->toBeTrue()
        ->and($event?->withoutOverlapping)->toBeTrue();
});
