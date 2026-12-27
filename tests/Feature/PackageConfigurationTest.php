<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Contracts\ConversationStore;
use Qiick\AiConversations\Erasure\ErasureReport;
use Qiick\AiConversations\Laravel\AiConversationsServiceProvider;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Services\ConversationConfigurationService;

it('checks the SDK and package tables and reports a missing context migration', function (): void {
    $this->artisan('ai-conversations:check')->expectsOutput('AI conversation configuration, schema and turn locks are valid.')->assertSuccessful();

    Schema::drop(ConversationContext::TABLE);
    $this->artisan('ai-conversations:check')
        ->expectsOutput('Missing AI conversation table: '.ConversationContext::TABLE)
        ->doesntExpectOutput('Missing AI conversation unique index: '.ConversationContext::TABLE.'.public_id')
        ->assertFailed();
})->group('schema-validation');

it('does not register the package migration when it is disabled', function (): void {
    config(['ai-conversations.migrations_load' => false]);
    $migrator = new Migrator($this->app->make('migration.repository'), $this->app->make('db'), $this->app->make('files'));
    $this->app->instance('migrator', $migrator);
    (new AiConversationsServiceProvider($this->app))->boot();

    expect($migrator->paths())->toBe([]);
});

it('schedules the retention command daily on one server when retention is configured', function (): void {
    config(['ai-conversations.retention.days' => 90]);
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains($event->command ?? '', 'ai-conversations:prune-conversations'));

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
    expect(collect(app(Schedule::class)->events())->contains(fn ($event): bool => str_contains($event->command ?? '', 'ai-conversations:prune-conversations')))
        ->toBeFalse();
})->with([
    'opted out' => [['ai-conversations.retention.days' => null, 'ai-conversations.retention.schedule' => true]],
    'disabled' => [['ai-conversations.retention.days' => 60, 'ai-conversations.retention.schedule' => false]],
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
    config(['ai-conversations.retention.days' => true]);
    $this->artisan('ai-conversations:prune-conversations')->assertFailed();
    config(['ai-conversations.retention.days' => 1]);
    $this->artisan('ai-conversations:prune-conversations', ['--dry-run' => true])->expectsOutput('Would prune 0 conversations or orphan messages.')->assertSuccessful();
});

it('falls back to nested defaults for an older published configuration', function (): void {
    config(['ai-conversations.retention' => []]);
    $settings = app(ConversationConfigurationService::class);
    expect($settings->retentionDays())->toBe(365)
        ->and($settings->shouldScheduleRetention())->toBeTrue();
});

it('rejects invalid published settings at boot with the full key', function (string $key, mixed $value): void {
    config([$key => $value]);

    expect(fn () => (new AiConversationsServiceProvider($this->app))->boot())
        ->toThrow(InvalidArgumentException::class, $key);
})->with([
    ['ai-conversations.retention.days', 'ninety'],
    ['ai-conversations.retention', 'ninety'],
    ['ai-conversations.retention.schedule', 'yes'],
    ['ai-conversations.organisations_table', 10],
    ['ai-conversations.organisations_table', 'bad table'],
    ['ai-conversations.participant_type', 'MissingModel'],
    ['ai-conversations.lock.store', 'missing-cache-store'],
    ['ai-conversations.lock', 'missing-cache-store'],
    ['ai-conversations.migrations_load', 'no'],
]);

it('reports missing context columns alongside invalid configuration', function (): void {
    Schema::table(ConversationContext::TABLE, fn (Blueprint $table) => $table->dropColumn(['metadata', 'schema_version']));
    config(['ai-conversations.retention.days' => 'ninety', 'ai-conversations.migrations_load' => 'invalid']);

    $this->artisan('ai-conversations:check')
        ->expectsOutput('ai-conversations.migrations_load must be a boolean.')
        ->expectsOutput('ai-conversations.retention.days must be a positive integer or null.')
        ->expectsOutput('Missing AI conversation column: '.ConversationContext::TABLE.'.metadata')
        ->expectsOutput('Missing AI conversation column: '.ConversationContext::TABLE.'.schema_version')
        ->assertFailed();
})->group('schema-validation');

it('lists every missing column and rejects nullable required columns and missing primary keys', function (): void {
    Schema::drop(ConversationContext::TABLE);
    Schema::create(ConversationContext::TABLE, fn (Blueprint $table) => $table->json('metadata')->nullable());
    Schema::create('incomplete_conversations', fn (Blueprint $table) => $table->string('placeholder'));
    Schema::create('incomplete_messages', fn (Blueprint $table) => $table->string('placeholder'));
    config(['ai.conversations.tables.conversations' => 'incomplete_conversations', 'ai.conversations.tables.messages' => 'incomplete_messages']);

    $check = $this->artisan('ai-conversations:check');
    $missing = [
        'incomplete_conversations' => ['id', 'title', 'participant_type', 'participant_id', 'created_at', 'updated_at'],
        'incomplete_messages' => ['id', 'conversation_id', 'agent', 'role', 'content', 'attachments', 'steps', 'usage', 'meta', 'status', 'participant_type', 'participant_id', 'created_at', 'updated_at'],
        ConversationContext::TABLE => ['id', 'public_id', 'conversation_id', 'organisation_id', 'metadata', 'schema_version', 'created_at', 'updated_at'],
    ];

    foreach ($missing as $table => $columns) {
        foreach ($columns as $column) {
            $check->expectsOutput($column === 'metadata'
                ? "AI conversation column must be non-nullable: {$table}.{$column}"
                : "Missing AI conversation column: {$table}.{$column}");
        }

        $check->expectsOutput("Missing AI conversation primary key: {$table}.id");
    }

    $check->expectsOutput('Missing AI conversation unique index: '.ConversationContext::TABLE.'.conversation_id')
        ->expectsOutput('Apply the required migrations. For a disposable beta database, see UPGRADING.md#upgrading-from-a-beta.')
        ->assertFailed();
})->group('schema-validation');

it('reports all missing tables when more than one configured table is unavailable', function (): void {
    config(['ai.conversations.tables.conversations' => 'missing_conversations', 'ai.conversations.tables.messages' => 'missing_messages']);
    $this->artisan('ai-conversations:check')
        ->expectsOutput('Missing AI conversation table: missing_conversations')
        ->expectsOutput('Missing AI conversation table: missing_messages')
        ->assertFailed();
})->group('schema-validation');

it('identifies an unavailable writer without printing connection details', function (): void {
    config(['ai.conversations.connection' => 'missing_conversation_writer']);
    $this->artisan('ai-conversations:check')
        ->expectsOutput('Could not inspect the AI conversation writer schema. Verify the SDK database connection.')
        ->assertFailed();
    config(['ai.conversations.connection' => null]);
});

it('detects missing indexes and foreign keys in the installed schema', function (): void {
    Schema::table(ConversationContext::TABLE, function (Blueprint $table): void {
        $table->dropUnique(['public_id']);
        $table->dropIndex(ConversationContext::ORGANISATION_INDEX);
        $table->dropForeign(['conversation_id']);
    });

    $this->artisan('ai-conversations:check')
        ->expectsOutput('Missing AI conversation unique index: '.ConversationContext::TABLE.'.public_id')
        ->expectsOutput('Missing AI conversation index: '.ConversationContext::TABLE.' (organisation_id, conversation_id)')
        ->expectsOutput('Incorrect AI conversation foreign key: '.ConversationContext::TABLE.'.conversation_id must reference agent_conversations.id with ON DELETE CASCADE.')
        ->assertFailed();
})->group('schema-validation');

it('rejects a cache store that cannot enforce turn locks', function (): void {
    config(['ai-conversations.lock.store' => 'null', 'cache.stores.null' => ['driver' => 'null']]);
    $this->artisan('ai-conversations:check')
        ->expectsOutput('ai-conversations.lock.store must support atomic locks.')->assertFailed();
});

it('rejects a custom cache store without lock support', function (): void {
    Cache::shouldReceive('store')->once()->with(null)->andReturn(Mockery::mock(['getStore' => new stdClass]));
    $this->artisan('ai-conversations:check')
        ->expectsOutput('ai-conversations.lock.store must support atomic locks.')->assertFailed();
});

it('reports an invalid lock store once during deploy validation', function (): void {
    config(['ai-conversations.lock.store' => 'missing_lock_store']);
    expect(Artisan::call('ai-conversations:check'))->toBe(1)
        ->and(substr_count(Artisan::output(), 'ai-conversations.lock.store must name a configured cache store or be null.'))->toBe(1);
});

it('reports when the configured store cannot acquire, contend for or release an exclusive lease', function (bool $canAcquire, bool $isExclusive, bool $canRelease): void {
    $lock = Mockery::mock(Lock::class);
    $lock->expects('get')->andReturn($canAcquire);
    $store = Mockery::mock(LockProvider::class);
    $store->shouldReceive('lock')->once()->ordered()->andReturn($lock);

    if ($canAcquire) {
        $lock->expects('release')->andReturn($canRelease);
        $contender = Mockery::mock(Lock::class);
        $contender->expects('get')->andReturn(! $isExclusive);

        if (! $isExclusive) {
            $contender->expects('release')->andReturn(true);
        }

        $store->shouldReceive('lock')->once()->ordered()->andReturn($contender);
    }

    Cache::shouldReceive('store')->once()->with(null)->andReturn(Mockery::mock(['getStore' => $store]));
    $this->artisan('ai-conversations:check')
        ->expectsOutput('ai-conversations.lock.store could not acquire and release an exclusive lock.')
        ->assertFailed();
})->with([
    'cannot acquire' => [false, true, true],
    'no contention' => [true, false, true],
    'cannot release' => [true, true, false],
]);

it('validates a configured organisation foreign key on the current schema', function (): void {
    config(['ai-conversations.organisations_table' => 'conversation_test_organisations']);
    $this->artisan('ai-conversations:check')->expectsOutput(
        'Incorrect AI conversation foreign key: agent_conversation_contexts.organisation_id must reference conversation_test_organisations.id with ON DELETE RESTRICT.',
    )->assertFailed();

    Schema::create('conversation_test_organisations', fn (Blueprint $table) => $table->uuid('id')->primary());

    try {
        Schema::table(ConversationContext::TABLE, function (Blueprint $table): void {
            $table->foreign('organisation_id')->references('id')->on('conversation_test_organisations')->restrictOnDelete();
        });
        $this->artisan('ai-conversations:check')->assertSuccessful();

        config(['ai-conversations.organisations_table' => Schema::getCurrentSchemaName().'.conversation_test_organisations']);
        $this->artisan('ai-conversations:check')->assertSuccessful();
    } finally {
        Schema::table(ConversationContext::TABLE, fn (Blueprint $table) => $table->dropForeign(['organisation_id']));
        Schema::drop('conversation_test_organisations');
    }
})->group('schema-validation');

it('validates foreign keys when the SDK connection uses a table prefix', function (): void {
    $prefix = 'conversation_check_';
    $tables = ['agent_conversations', 'agent_conversation_messages', ConversationContext::TABLE];

    foreach ($tables as $table) {
        Schema::rename($table, $prefix.$table);
    }

    DB::connection()->setTablePrefix($prefix);

    try {
        $this->artisan('ai-conversations:check')->assertSuccessful();
    } finally {
        DB::connection()->setTablePrefix('');

        foreach (array_reverse($tables) as $table) {
            Schema::rename($prefix.$table, $table);
        }
    }
})->group('schema-validation');

it('names the required SDK store when a custom binding is installed', function (): void {
    app()->bind(ConversationStore::class, fn () => Mockery::mock(ConversationStore::class));

    expect(fn () => app(ConversationStore::class))->toThrow(LogicException::class, 'requires the stock Laravel AI SDK DatabaseConversationStore binding');
});

it('combines deleted and anonymised counts in a fleet-format report', function (): void {
    $report = new ErasureReport('test', 'anonymise', false, [
        'first' => ['deleted' => 1, 'anonymised' => 2, 'kept' => 4, 'reason' => null],
        'second' => ['deleted' => 3, 'anonymised' => 1, 'kept' => 2, 'reason' => null],
    ]);
    expect($report->changed())->toBe(7);
});
