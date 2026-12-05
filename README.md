# Laravel AI Conversations

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/qiick-io/laravel-ai-conversations/badge)](https://scorecard.dev/viewer/?uri=github.com/qiick-io/laravel-ai-conversations)

Organisation-scoped conversation memory for the Laravel AI SDK. The package keeps the SDK's conversation and message tables and adds one context row per conversation. It resolves the owner and active organisation on each access, including queued turns and tool approvals.

## Installation

The package supports PHP 8.4 and 8.5, Laravel 12 and 13, and Laravel AI SDK 1.4.2 or later in the 1.x line.
Before the first beta tag, install `dev-develop` in a development or test app.

```bash
composer require 'qiick/laravel-ai-conversations:dev-develop'
php artisan vendor:publish --provider='Laravel\Ai\AiServiceProvider'
php artisan vendor:publish --tag=ai-conversations-config
```

Skip the SDK publish step if the application already manages its SDK migrations.
Set `ai-conversations.organisations_table` before the first migration if the
context table should reference a UUID-keyed organisation table on the same
connection as the SDK tables. The package loads its context migration by default.
Ensure the SDK migrations run before it.

```bash
php artisan migrate
php artisan ai-conversations:check
```

Run `ai-conversations:check` in the deployment pipeline after migrations. It
exits non-zero if a configured SDK table or the context table is missing.

## Using conversation memory
1. With Laravel Access, set the verified web actor and team before calling an agent. If the application has additional membership or permissions checks, bind its own ConversationPolicyContract adapter.
2. For direct UI queries, use ConversationAccessService::visibleTo() or find(). Pass the resolved SDK ID to the SDK. Use the context's UUIDv7 as the public ID in new application contracts.
3. Wrap complete turns in ConversationTurnService with a shared lock store and a lease covering provider, tool and persistence timeouts. Queue handlers must reconstruct and revalidate the verified organisation and actor first.
4. Register ConversationExporterService and AiConversationsEraser with the application's personal-data orchestration. Before erasure, deactivate the subject under the same account lock the write policy uses.

Set AI_CONVERSATIONS_RETENTION_DAYS to a positive integer to enable daily pruning. The default is null. Preview the count with php artisan ai-conversations:prune --dry-run. The scheduler requires a shared cache when running on several hosts.

Applications with an existing compatible context table should disable the package migration in their committed configuration. See [UPGRADING.md](UPGRADING.md) for existing data and rollback.

CI uses PHPStan max for PHP static analysis.

## Documentation

- [Public API](docs/public-api.md)
- [Security checklist](docs/security-checklist.md)
- [Changelog](CHANGELOG.md)
- [Dependencies and privacy inventory](docs/dependencies.md)
- [Contributing](CONTRIBUTING.md)
- [Security](SECURITY.md)

Licensed under MIT.
