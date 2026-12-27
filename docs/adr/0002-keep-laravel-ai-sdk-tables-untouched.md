# 0002 Keep Laravel AI SDK tables untouched

## Status

Accepted

## Date

2026-11-23

## Context

Editing vendor conversation tables would break SDK upgrades and fleet conformance that forbids changing published upstream schemas.

## Decision

Conversation and message storage stays on the Laravel AI SDK's published migrations and database store binding. This package never edits those vendor tables. Organisation isolation and host metadata live in an additive side table on the same connection.

## Alternatives considered

- Replace the SDK store with a qiick-owned schema: rejected; replay and SDK features depend on upstream tables.
- Patch vendor migrations in products: rejected by conformance and upgrade safety.

## Consequences

SDK migrations run before the package context migration. Hosts configure UTC database sessions where the SDK converts timestamps through the connection zone.

## Links

- Related: [0003 Context side table with public UUID](0003-context-side-table-with-public-uuid.md)
