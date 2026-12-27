# Docs

Laravel AI Conversations is organisation-scoped conversation memory for the
Laravel AI SDK: it keeps the SDK's conversation and message tables and adds one
context row per conversation, resolving the owner and active organisation on
each access, including queued turns and tool approvals.

## Tutorials

- [Installation](../README.md) — install the package, migrate its context table
  and wire up the verified actor and organisation.

## How-to guides

- [Security checklist](security-checklist.md) — harden an AI conversations
  deployment.

## Reference

- [Public API](public-api.md) — the public surface and the deprecation policy.
- [Dependencies](dependencies.md) — the `composer.json` require tree.

## Explanation

- [Design decisions](decisions/) — dated decisions about scope and the 1.0 gaps.
