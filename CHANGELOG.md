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

### Upgrade notes

Pre-release schema changes are part of the context create migration. Reset disposable beta tables before evaluating the new schema. Keep populated tables and apply the equivalent host-owned schema changes. See the [beta-to-1.0 upgrade guide](UPGRADING.md#upgrading-from-a-beta).

Replace `dev-develop` with `^1.0@RC`. The context migration is frozen from this release on. See [UPGRADING.md](UPGRADING.md#upgrading-from-dev-develop-to-100-rc1).

[Unreleased]: https://github.com/qiick-io/laravel-ai-conversations/compare/v1.0.0-rc.1...develop
[1.0.0-rc.1]: https://github.com/qiick-io/laravel-ai-conversations/releases/tag/v1.0.0-rc.1
