# Laravel AI Conversations

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/qiick-io/laravel-ai-conversations/badge)](https://scorecard.dev/viewer/?uri=github.com/qiick-io/laravel-ai-conversations)

Organisation-scoped conversation memory for the Laravel AI SDK. The package keeps the SDK's conversation and message tables and adds one context row per conversation. It resolves the owner and active organisation on each access, including queued turns and tool approvals.

## Installation

The first release is planned as 0.1.0-beta. The package supports PHP 8.4 and 8.5, Laravel 12 and 13, and Laravel AI SDK 1.4.2 or later in the 1.x line.

1. Publish and run the SDK migrations using the application's normal deployment process. Install the package and migrate its context table. Configure an optional same-connection organisation FK before the first migration.
2. With Laravel Access, set the verified web actor and team before calling an agent. If the application has additional membership or permissions checks, bind its own ConversationPolicyContract adapter.
3. For direct UI queries, use ConversationAccessService::visibleTo() or find(). Pass the resolved SDK ID to the SDK. Use the context's UUIDv7 as the public ID in new application contracts.
4. Wrap complete turns in ConversationTurnService with a shared lock store and a lease covering provider, tool and persistence timeouts. Queue handlers must reconstruct and revalidate the verified organisation and actor first.
5. Register ConversationExporterService and AiConversationsEraser with the application's personal-data orchestration. Before erasure, deactivate the subject under the same account lock the write policy uses.

Set AI_CONVERSATIONS_RETENTION_DAYS to a positive integer to enable daily pruning. The default is null. Preview the count with php artisan ai-conversations:prune --dry-run. The scheduler requires a shared cache when running on several hosts.

Applications with an existing compatible context table should disable the package migration in their committed configuration. See [UPGRADING.md](UPGRADING.md) for existing data and rollback.

CI uses PHPStan max for PHP static analysis.

## Documentation

- [Public API](docs/public-api.md)
- [Dependencies and privacy inventory](docs/dependencies.md)
- [Contributing](CONTRIBUTING.md)
- [Security](SECURITY.md)

Licensed under MIT.
