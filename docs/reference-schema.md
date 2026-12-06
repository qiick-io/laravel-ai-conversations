# Conversation storage

The Laravel AI SDK owns the conversations and messages tables. Their names and connection come from `ai.conversations.tables` and `ai.conversations.connection`. The package creates `agent_conversation_contexts` on that connection.

| Context column | Stored format |
| --- | --- |
| `id` | Internal bigint primary key |
| `public_id` | Unique UUIDv7 for host contracts and audit events |
| `conversation_id` | Unique SDK UUID, stored as a 36-character string. References the configured SDK conversations table with cascading deletion. |
| `organisation_id` | Lowercase organisation UUID. If `ai-conversations.organisations_table` is set, references its `id` with restricted deletion. Leads the composite `(organisation_id, conversation_id)` index. |
| `metadata` | Non-null JSON, initialized to an empty object. The host can set its own metadata through `ConversationContext` after authorizing access and checking the version. Keep credentials and replay data outside this field. |
| `schema_version` | Non-null unsigned small integer. Version 1 defines the context envelope and its host-owned JSON metadata field. |
| `created_at`, `updated_at` | Non-null date/time values stored and interpreted in UTC |

The store explicitly writes the current context version. Interactive listing, lookups, replay and writes require a supported version. Export and deletion still cover rows with unknown versions without interpreting their metadata.

The package writes SDK conversation and message timestamps in UTC, including updates from approval decisions. The SDK owns those column types. Configure UTC database sessions for MySQL and MariaDB because the SDK's timestamp columns convert through the connection's session zone. Host code reading raw SDK dates should interpret them as UTC.

Conversation content, titles and metadata are plaintext in SQL. Hosts that require encryption at rest configure it on the database or storage volume. The package stores no credential hashes, signing keys or algorithm fields. Provider replay fields use the SDK's long-text storage. UUIDv7 values disclose an approximate creation time.
