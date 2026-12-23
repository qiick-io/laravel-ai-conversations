# Laravel AI Conversations repository rules

Read before changing conversation access, queued turns, tool approvals, storage, retention, export, erasure or tests.

- Use the [public API](../public-api.md), [security checklist](../security-checklist.md) and [dependency and privacy inventory](../dependencies.md) for affected contracts. The SDK owns the conversation and message tables. The package adds one context row per conversation and resolves the verified owner and active organisation on each access.
- Follow the [integration guide](../../README.md#installation) for the application policy adapter, public and SDK conversation IDs, and complete turn locks. Queue handlers reconstruct and revalidate the verified organisation and actor. The lock lease must cover provider, tool and persistence timeouts.
- Register the exporter and eraser with the product's personal-data orchestration. Before erasure, deactivate the subject under the same account lock the write policy uses. See the [upgrade guide](../../UPGRADING.md) for existing data and rollback.
- Follow [CONTRIBUTING.md](../../CONTRIBUTING.md) when preparing a PR. Explain storage, permissions and privacy effects and link the relevant regression tests. Record consumer-visible changes in a `changelog.d/` fragment and upgrade steps in the upgrade guide. The maintainer signs release tags.
