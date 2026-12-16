# Laravel AI Conversations

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/qiick-io/laravel-ai-conversations/badge)](https://scorecard.dev/viewer/?uri=github.com/qiick-io/laravel-ai-conversations)

Organisation-scoped conversation memory for the Laravel AI SDK. The package keeps the SDK's conversation and message tables and adds one context row per conversation. It resolves the owner and active organisation on each access, including queued turns and tool approvals.

## Installation

The package supports PHP 8.4 and 8.5, Laravel 12 and 13, and Laravel AI SDK 1.4.2 or later in the 1.x line. The database matrix covers SQLite, MySQL, MariaDB and PostgreSQL.

The package is pre-release. Use `dev-develop` for evaluation until there is a tagged release. The first 1.0 release candidate follows a compatible Laravel Access 1.x release.

```bash
composer require 'qiick/laravel-ai-conversations:dev-develop'
php artisan vendor:publish --provider='Laravel\Ai\AiServiceProvider'
php artisan vendor:publish --tag=ai-conversations-config
```

Skip the SDK publish step if the application already manages its SDK migrations. Keep the stock SDK database store binding. Configure MySQL and MariaDB connections with a UTC session time zone.
Set `ai-conversations.organisations_table` before the first migration if the
context table should reference a UUID-keyed organisation table on the same
connection as the SDK tables. The package loads its context migration by default.
Ensure the SDK migrations run before it.

```bash
php artisan migrate
php artisan ai-conversations:check
```

Run `ai-conversations:check` in the deployment pipeline after migrations. A
successful check verifies configuration, the writer schema and the configured turn lock store.

In an application with Laravel Boost, run `php artisan boost:install` and select the package when prompted to install its [guidelines](resources/boost/guidelines/core.blade.php) and [skill](resources/boost/skills/qiick-ai-conversations-resume-turn/SKILL.md).

## Using conversation memory
1. With Laravel Access, set the verified web actor and team before calling an agent. Keep an active Access membership principal for each user in their organisation. Bind a `ConversationPolicyContract` adapter if the host uses another membership store or needs write permissions beyond ownership.
2. Use `ConversationAccessService::visibleTo()` and `find()` for scoped lists and lookups. Pass the resolved SDK ID to the SDK and use the context's UUIDv7 in application contracts. The SDK's `HasConversations::conversations()` relation has no organisation filter.
3. Wrap every turn in `ConversationTurnService` with a shared lock store and a lease covering provider, tool and persistence timeouts. Queue handlers revalidate the actor and organisation from IDs before starting a turn. See the [integration examples](docs/public-api.md#access-turns-and-lifecycle).
4. Register `AiConversationsExporter` and `AiConversationsEraser` with the application's personal-data orchestration. Before erasure, deactivate the account or scoped membership under the locks the write policy uses.

The default retention is 365 inactive days. Set `AI_CONVERSATIONS_RETENTION_DAYS` to a positive integer to change it, or set `ai-conversations.retention.days` to `null` to disable it. Preview the count with `php artisan ai-conversations:prune-conversations --dry-run`. Multiple scheduler hosts need a shared cache.

Applications with an existing compatible context table should disable the package migration in their committed configuration. See [UPGRADING.md](UPGRADING.md) for existing data and rollback.

CI uses PHPStan max for PHP static analysis.

## Documentation

- [Public API](docs/public-api.md)
- [Stored schema](docs/reference-schema.md)
- [Security checklist](docs/security-checklist.md)
- [Changelog](CHANGELOG.md)
- [Dependencies and privacy inventory](docs/dependencies.md)
- [Contributing](CONTRIBUTING.md)
- [Security](SECURITY.md)

Licensed under MIT.
