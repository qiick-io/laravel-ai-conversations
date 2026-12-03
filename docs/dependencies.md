# Dependencies and privacy inventory

| Dependency | Use |
| --- | --- |
| `php` | PHP 8.4 or newer in the 8.x line. |
| `illuminate/console` | Artisan commands and scheduling. |
| `illuminate/contracts` | Container, cache locks and event dispatch. |
| `illuminate/database` | Transactions, migrations and Eloquent. |
| `illuminate/support` | Provider discovery and configuration. |
| `laravel/ai` | The SDK database store, models and tables. |
| `qiick/laravel-access` (optional) | Verified web actor and active team. Hosts may bind their own policy. |

The tests install Testbench, Pest, Larastan, Pint and the current Laravel Access contract. The package introduces no HTTP destinations, telemetry or external installations.

| Storage | Data | Lifecycle |
| --- | --- | --- |
| SDK conversations | Participant morph and key, title, activity times | Owner-only organisation scope, inactivity retention and subject erasure. |
| SDK messages | Participant, user and assistant text, SDK attachments, replay steps, usage, metadata and status | Deleted with the history. Subject erasure and retention cover legacy orphan messages. |
| Contexts | Public conversation UUID, SDK ID, organisation UUID, host metadata, version and UTC dates | Cascades with the SDK conversation. |
| Lock store | Short-lived lease keyed by SDK conversation ID | Expires automatically and releases after the turn. Use a shared cache in multi-host deployments. |
| Host audit sink | Public conversation and organisation UUIDs, action, surface and outcome | Configure retention in the host. Subject erasure produces aggregate counts only. |

Export includes conversational text and an opt-in projection of safe metadata. Tool traces, raw provider metadata and attachment references are omitted from this export. The package deletes SQL message rows, including their serialized attachment references and tool traces. Products that store uploaded files or enable provider-side conversation copies must inventory, export and erase those copies through their own storage and provider integration. Provider calls and tools stay in the application.
