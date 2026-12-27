<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Tests\Support;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Laravel\Ai\AiServiceProvider;
use Orchestra\Testbench\TestCase;
use Qiick\AiConversations\Laravel\AiConversationsServiceProvider;
use RuntimeException;

abstract class PackageTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Process::preventStrayProcesses();
    }

    protected function getPackageProviders($app): array
    {
        return [AiServiceProvider::class, AiConversationsServiceProvider::class];
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/vendor/laravel/ai/database/migrations');
    }

    protected function defineEnvironment($app): void
    {
        $config = $app['config'];
        $config->set('cache.default', 'array');
        $config->set('ai-conversations.participant_type', User::class);
        $connection = getenv('GITHUB_ACTIONS') === 'true' ? getenv('DB_CONNECTION') : false;

        if ($connection === false || $connection === 'sqlite') {
            $config->set('database.default', 'sqlite');
            $config->set('database.connections.sqlite.url', null);
            $config->set('database.connections.sqlite.database', ':memory:');

            return;
        }

        if (! in_array($connection, ['mysql', 'mariadb', 'pgsql'], true) || getenv('DB_DATABASE') !== 'qiick_package') {
            throw new RuntimeException('Database tests require the dedicated CI package database.');
        }

        $config->set('database.default', $connection);
        $config->set("database.connections.{$connection}.url", null);
        $config->set("database.connections.{$connection}.host", '127.0.0.1');
        $config->set("database.connections.{$connection}.unix_socket", '');
        $config->set("database.connections.{$connection}.database", 'qiick_package');
    }
}
