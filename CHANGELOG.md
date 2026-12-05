# Changelog

## [Unreleased]

### Added

- Organisation-scoped conversation memory for the Laravel AI SDK, with atomic
  context creation, owner authorization and turn locking.
- Subject export and erasure, configurable pruning and lifecycle audit events.
- The `ai-conversations:check` deployment check for the SDK and context tables.

### Upgrade notes

The first beta has no prior tagged version. See the [installation guide](README.md#installation)
for a new integration or the [upgrade guide](UPGRADING.md) for existing conversation data.

[Unreleased]: https://github.com/qiick-io/laravel-ai-conversations/compare/main...develop
