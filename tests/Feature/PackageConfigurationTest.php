<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Qiick\AiConversations\Erasure\ErasureReport;
use Qiick\AiConversations\Laravel\AiConversationsServiceProvider;
use Qiick\AiConversations\Models\ConversationContext;

it('checks the SDK and package tables and reports a missing context migration', function (): void {
    $this->artisan('ai-conversations:check')->expectsOutput('AI conversation tables are available.')->assertSuccessful();

    Schema::drop(ConversationContext::TABLE);
    $this->artisan('ai-conversations:check')->expectsOutput('Missing AI conversation table: '.ConversationContext::TABLE)->assertFailed();
})->group('schema-validation');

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

it('requires both configured SDK tables during deploy checks', function (string $table): void {
    config(['ai.conversations.tables.'.$table => 'test_missing_sdk_table']);
    $this->artisan('ai-conversations:check')->expectsOutput('Missing AI conversation table: test_missing_sdk_table')->assertFailed();
})->with(['conversations', 'messages']);

it('publishes the configuration and migration under distinct tags', function (): void {
    $package = dirname(__DIR__, 2);
    $provider = AiConversationsServiceProvider::class;
    expect(ServiceProvider::pathsToPublish($provider, 'ai-conversations-config'))->toBe([
        $package.'/src/Laravel/../../config/ai-conversations.php' => config_path('ai-conversations.php'),
    ])->and(ServiceProvider::pathsToPublish($provider, 'ai-conversations-migrations'))->toBe([
        $package.'/src/Laravel/../../database/migrations' => database_path('migrations'),
    ]);
});

it('skips scheduling when retention is unset or disabled by the host', function (array $settings): void {
    config($settings);
    expect(collect(app(Schedule::class)->events())->contains(fn ($event): bool => str_contains($event->command ?? '', 'ai-conversations:prune')))
        ->toBeFalse();
})->with([
    'unset' => [['ai-conversations.retention_days' => null, 'ai-conversations.schedule_prune' => true]],
    'disabled' => [['ai-conversations.retention_days' => 60, 'ai-conversations.schedule_prune' => false]],
]);

it('uses the SDK connection and casts context version and metadata', function (): void {
    config(['ai.conversations.connection' => 'ai_history']);
    $context = new ConversationContext;
    $context->setRawAttributes(['schema_version' => '2', 'metadata' => '{"enabled":true}']);
    expect($context->getConnectionName())->toBe('ai_history')
        ->and($context->schema_version)->toBe(2)
        ->and($context->metadata)->toBe(['enabled' => true]);
    config(['ai.conversations.connection' => null]);
    expect($context->getConnectionName())->toBeNull();
});

it('validates retention settings and accepts the positive integer floor', function (): void {
    config(['ai-conversations.retention_days' => true]);
    $this->artisan('ai-conversations:prune')->assertFailed();
    config(['ai-conversations.retention_days' => 1]);
    $this->artisan('ai-conversations:prune', ['--dry-run' => true])->expectsOutput('Would prune 0 conversations or orphan messages.')->assertSuccessful();
});

it('combines deleted and anonymised counts in a fleet-format report', function (): void {
    $report = new ErasureReport('test', 'anonymise', false, [
        'first' => ['deleted' => 1, 'anonymised' => 2, 'kept' => 4, 'reason' => null],
        'second' => ['deleted' => 3, 'anonymised' => 1, 'kept' => 2, 'reason' => null],
    ]);
    expect($report->changed())->toBe(7);
});
