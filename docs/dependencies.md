# Dependencies and privacy inventory

| Dependency | Constraint | Why this minimum | What it provides | What the package replaces or extends | Maintainer | License | Risk | Exit plan |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| `php` | `^8.4` | PHP 8.4 is the first runtime tested for this package. | Runtime for the store, policy, services and DTOs. | Platform requirement. | PHP Group | PHP-3.01 | Hosts running PHP 8.3 cannot install this package. | Keep runtime version changes behind the same package API. |
| `illuminate/console` | `^12.0 \|\| ^13.0` | Laravel 12 is the oldest supported host major. | Artisan command registration and the scheduler. | Adds the check and prune commands and an optional daily job. | Laravel | MIT | Distributed scheduling needs a shared cache. | Wire the same lifecycle service to equivalent host commands and scheduling. |
| `illuminate/contracts` | `^12.0 \|\| ^13.0` | Match the oldest supported host major. | Container, cache-lock and event contracts. | Uses the host's bindings, shared locks and dispatcher. | Laravel | MIT | Lock guarantees depend on the configured store. | Adapt equivalent host bindings, locks and dispatch behind the existing public services. |
| `illuminate/database` | `^12.0 \|\| ^13.0` | Match the oldest supported host major. | Transactions, migrations, Eloquent and schema inspection. | Adds a context model and table alongside the SDK's own tables. | Laravel | MIT | Schema and locking behavior vary by database engine. | Keep table and transaction semantics in a storage adapter behind the same services. |
| `illuminate/support` | `^12.0 \|\| ^13.0` | Match the oldest supported host major. | Service provider, configuration merge, UUID and collection helpers. | Registers and decorates the SDK store through the host container. | Laravel | MIT | Provider lifecycle changes can affect decorator registration. | Preserve the same bindings and value formats in a host integration layer. |
| `laravel/ai` | `^1.4.2` | 1.4.2 is the SDK baseline for the conversation and approval contracts used by the decorator. | Database conversation store, models, tables, streams and replay. | Decorates `ConversationStore` and wraps lazy responses to hold the turn lease. Retains the SDK schemas and replay contract. | Laravel | MIT | Store or replay changes could affect owner checks, approvals or persistence. | Implement a compatible store adapter against the existing tables and verify owner, replay and privacy behavior before switching. |

`qiick/laravel-access` is an optional host integration. The default policy uses
its verified web actor, active team and persisted user principal. A host can bind its own
`ConversationPolicyContract` instead. The package introduces no HTTP destinations,
telemetry or external installations.

| Storage | Data | Lifecycle |
| --- | --- | --- |
| SDK conversations | Participant morph and key, title, activity times | Owner-only organisation scope, inactivity retention and subject erasure. |
| SDK messages | Participant, user and assistant text, SDK attachments, replay steps, usage, metadata and status | Deleted with the history. Subject erasure also removes the subject's messages inside other histories. A global erasure and retention cover legacy orphan messages. |
| Contexts | Public conversation UUID, SDK ID, organisation UUID, host metadata, version and UTC dates | Cascades with the SDK conversation. |
| Lock store | Short-lived lease keyed by SDK conversation ID | Uses `ai-conversations.lock.store` or the default cache store. Expires automatically and releases after the turn. |
| Host audit sink | Public conversation and organisation UUIDs, action, request ID, package, surface and outcome | Configure retention in the host. Subject erasure produces aggregate counts only. |

## Privacy by default

The package prunes histories after 365 inactive days by default. Hosts can use a shorter period down to one day. The package manages SQL storage and adds no telemetry. Text and metadata are plaintext in SQL. Hosts manage encryption at rest at the database or volume level.

## Export and erasure

The package export includes conversation and message text, safe context identifiers and timestamps. Host context metadata, tool arguments and results, replay steps, provider metadata, usage and attachment references are outside the package projection. The product's export orchestrator supplies the relevant portions for subject-access requests after filtering credentials and other people's data.

The package deletes the SQL message rows, including serialized attachment references and tool traces. Products inventory, export and erase uploaded files and provider-side conversation copies through their own storage and provider integration. Provider calls and tools stay in the application.
