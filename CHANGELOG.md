# Changelog

## [Unreleased]

### Added

- Organisation-scoped conversation memory for the Laravel AI SDK, with atomic
  context creation, owner authorization and turn locking.
- Subject export and erasure, configurable pruning and lifecycle audit events.
- The `ai-conversations:check` deployment check for the SDK and context tables.

### Changed before 1.0

- The deployment check validates configuration, writer columns, context keys and turn lock exclusivity.
- The default Access policy rechecks the locked account and membership. Host policies can authorize individual write operations.
- The fleet exporter and eraser accept subject IDs and support organisation-scoped requests, including subject messages in legacy histories owned by another participant.
- Contexts use explicit format versions and an organisation lookup index. The package writes UTC timestamps across the SDK and context tables.
- Turn locks use a configurable store and a versioned key. Retention defaults to 365 inactive days and runs through `ai-conversations:prune-conversations`.
- Lifecycle events include committed approval writes. Hosts can remove complete organisation histories and receive SDK, public and organisation IDs for artifact cleanup.

### Upgrade notes

Pre-release schema changes are part of the context create migration. Reset disposable beta tables before evaluating the new schema. Keep populated tables and apply the equivalent host-owned schema changes. See the [beta-to-1.0 upgrade guide](UPGRADING.md#upgrading-from-a-beta).

[Unreleased]: https://github.com/qiick-io/laravel-ai-conversations/compare/main...develop
