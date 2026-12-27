# Changelog

This project follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.0.0-rc.1] - 2026-12-27

### Added

- Organisation-scoped conversation memory for the Laravel AI SDK, with atomic
  context creation, owner authorization and turn locking.
- Subject export and erasure, configurable pruning and lifecycle audit events.
- The `ai-conversations:check` deployment check for the SDK and context tables.
- Laravel Boost guidelines and the `qiick-ai-conversations-resume-turn` skill, installed with `php artisan boost:install`.

### Changed

- **Contributing:** a pull request now records its changes in its own file in `changelog.d/` instead of `CHANGELOG.md`. The release pull request folds the files into the new version section. CI fails when a pull request adds lines under `[Unreleased]`.
- **Support policy.** `SECURITY.md` says how long a major version is supported. The current major version gets every fix. The previous one gets security fixes for 6 months after the next one ships, and never past the end of security support of the newest Laravel version it supports.
- **Installation.** The README and the Laravel Boost guideline install the package with `^1.0@RC` instead of `dev-develop`.

### Changed before 1.0

- The deployment check validates configuration, writer columns, context keys and turn lock exclusivity.
- The default Access policy rechecks the locked account and membership. Host policies can authorize individual write operations.
- The fleet exporter and eraser accept subject IDs and support organisation-scoped requests, including subject messages in legacy histories owned by another participant.
- Contexts use explicit format versions and an organisation lookup index. The package writes UTC timestamps across the SDK and context tables.
- Turn locks use a configurable store and a versioned key. Retention defaults to 365 inactive days and runs through `ai-conversations:prune-conversations`.
- Lifecycle events include committed approval writes. Hosts can remove complete organisation histories and receive SDK, public and organisation IDs for artifact cleanup.

### Security

- **Visible perimeter.** The builder from `ConversationAccessService::visibleTo()` applies the owner and organisation filter as a scope. An `orWhere()` the caller adds can no longer return conversations of another owner or organisation, also when no actor is resolved.
- **Account state.** The default `AccessConversationPolicy` denies access when the account table has no `deactivated_at` column, instead of treating every account as active.
- **Tool approvals.** The package checks the `Approve` operation before the Laravel AI SDK runs an approved tool, for `prompt()`, queued `InvokeAgent` jobs and streams, and for agents that remember conversations through the SDK trait or only its contract. Before, the check ran only when the SDK stored the results, after the tools had run. A streamed resume is checked against the conversation the SDK captured for that invocation. An unwrapped streamed resume, and a resume without a stored conversation, are refused.
- **Stream replay.** `ConversationTurnService::wrapStream()` refuses a stream whose SDK conversation differs from the given ID, binds replay to the organisation of the first iteration and, for a new conversation, takes the lease and checks the conversation once the SDK has stored it. The first iteration of a new remembered stream is no longer refused.

### Upgrade notes

Pre-release schema changes are part of the context create migration. Reset disposable beta tables before evaluating the new schema. Keep populated tables and apply the equivalent host-owned schema changes. See the [beta-to-1.0 upgrade guide](UPGRADING.md#upgrading-from-a-beta).

Replace `dev-develop` with `^1.0@RC`. The context migration is frozen from this release on. See [UPGRADING.md](UPGRADING.md#upgrading-from-dev-develop-to-100-rc1).

A host that uses the default Access policy needs a nullable `deactivated_at` column on its users table, as the fleet users schema has. Without it, every conversation access is denied.

Pass every streamed tool-approval resume through `ConversationTurnService::wrapStream()`. An unwrapped stream with approval decisions throws `AuthorizationException`.

[Unreleased]: https://github.com/qiick-io/laravel-ai-conversations/compare/v1.0.0-rc.1...develop
[1.0.0-rc.1]: https://github.com/qiick-io/laravel-ai-conversations/releases/tag/v1.0.0-rc.1
