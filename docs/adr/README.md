# Architecture Decision Records

Package-specific architecture decisions for `qiick/laravel-ai-conversations`. Fleet-wide decisions (shared packages, migrations freeze, conventions, security defaults) live once in [`qiick-io/app-ui` `docs/adr/`](https://github.com/qiick-io/app-ui/tree/develop/docs/adr) and are linked from here when useful, not copied.

Format: [MADR-light](https://github.com/adr/madr/blob/main/docs/madr-light/template.md).

## Index

| # | Title | Date | Status |
|---|-------|------|--------|
| 0001 | Extract organisation-scoped conversation memory | 2026-12-03 | Accepted |
| 0002 | Keep Laravel AI SDK tables untouched | 2026-11-23 | Accepted |
| 0003 | Context side table with public UUID | 2026-12-03 | Accepted |
| 0004 | Turn locking and access policy in the package | 2026-12-03 | Accepted |
| 0005 | Standard exporter and eraser | 2026-11-24 | Accepted |
| 0006 | Ship Laravel Boost guidance in the package | 2026-12-16 | Accepted |

## Fleet decisions this package implements

- [Shared packages for cross-cutting concerns](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0007-shared-packages-cross-cutting.md)
- [Core hardening and migrations freeze](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0006-core-hardening-and-migrations-freeze.md)
- [Fleet conventions](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0008-fleet-conventions.md)

## How to add a new ADR

1. Add `NNNN-kebab-title.md` with the next number.
2. Use Status, Date, Context, Decision, Alternatives considered, Consequences, Links.
3. Keep the record to one screen; link fleet ADRs in app-ui instead of restating them.
4. Update this index.
