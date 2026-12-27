# 0004 Turn locking and access policy in the package

## Status

Accepted

## Date

2026-12-03

## Context

Queued turns, tool approvals and concurrent writers can interleave against the same conversation. The SDK message table also lacks a foreign key back to a host account, so writes need an explicit lock.

## Decision

Hosts wrap turns in `ConversationTurnService` with a shared lock store and a lease covering provider, tool and persistence timeouts. Queue handlers revalidate actor and organisation from ids before starting a turn. With Laravel Access, the verified web actor and team are set before agent calls; products may bind `ConversationPolicyContract` for other membership stores. Shared write transactions lock the host account and conversation before storing messages.

## Alternatives considered

- Rely on SDK-only concurrency: rejected; it cannot enforce organisation membership or host account locks.
- Per-product lock wrappers: rejected; the race is identical everywhere.

## Consequences

Deployments with multiple scheduler hosts need a shared cache for locks and retention prune. Default retention is 365 inactive days unless configured otherwise.

## Links

- [Public API](https://github.com/qiick-io/laravel-ai-conversations/blob/develop/docs/public-api.md)
