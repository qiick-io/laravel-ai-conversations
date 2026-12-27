# 0001 Extract organisation-scoped conversation memory

## Status

Accepted

## Date

2026-12-03

## Context

The Laravel AI SDK stores conversations without an organisation boundary. Products that isolate data per organisation need the same access policy and lifecycle without forking the SDK.

## Decision

`qiick/laravel-ai-conversations` centralises organisation-scoped conversation memory for the Laravel AI SDK: access policy, context rows, turn lifecycle and privacy hooks. Products keep using the SDK for model calls and replay; the package adds the missing tenancy and authorization layer.

## Alternatives considered

- Copy a side table into each product: rejected; access and turn locking would drift.
- Fork the SDK schemas: rejected; conformance forbids editing vendor tables.

## Consequences

The first 1.0 release candidate follows a compatible Laravel Access 1.x release. Products run `ai-conversations:check` after migrate.

## Links

- Fleet: [Shared packages](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0007-shared-packages-cross-cutting.md)
