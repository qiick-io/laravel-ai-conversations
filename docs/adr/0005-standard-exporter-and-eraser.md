# 0005 Standard exporter and eraser

## Status

Accepted

## Date

2026-11-24

## Context

Conversation content is personal data. Products already orchestrate export and erasure across packages and need the same entry shape here.

## Decision

The package ships `AiConversationsExporter` and `AiConversationsEraser` for product privacy orchestration. Before erasure, products deactivate the account or scoped membership under the locks the write policy uses. Old history without a verified context remains reachable only through authorized privacy orchestration.

## Alternatives considered

- Delete SDK rows only from product code: rejected; context rows, locks and retention would be missed.
- Cascade erasure without membership deactivation: rejected; concurrent turns could rewrite personal data during the run.

## Consequences

Products register the exporter and eraser beside the other package erasers. Retention prune is separate from erasure and can be disabled explicitly.

## Links

- Fleet: [Shared packages](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0007-shared-packages-cross-cutting.md)
