# 0003 Context side table with public UUID

## Status

Accepted

## Date

2026-12-03

## Context

SDK conversation ids are not organisation-scoped and are awkward as the only public identifier for host APIs and audit.

## Decision

The package creates `agent_conversation_contexts` with a UUIDv7 `public_id`, a unique SDK `conversation_id`, a required `organisation_id`, opaque host `metadata`, and `schema_version`. Interactive reads and writes require a supported schema version. Export and erasure still cover unknown versions without interpreting metadata. Optional foreign keys to a product organisations table use restrict on delete.

## Alternatives considered

- Encode organisation inside SDK metadata only: rejected; listing and enforcement need a real column and index.
- Use the SDK id as the only public id: rejected; host contracts and audit need a stable UUIDv7 the package controls.

## Consequences

Hosts authorize before mutating metadata. Credentials and replay material stay out of `metadata`. Content remains plaintext in SQL unless the operator encrypts the database volume.

## Links

- [Reference schema](https://github.com/qiick-io/laravel-ai-conversations/blob/develop/docs/reference-schema.md)
