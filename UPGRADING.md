# Upgrading

## Upgrading from `dev-develop` to 1.0.0-rc.1

Replace the `dev-develop` constraint with `^1.0@RC` in the product's `composer.json` and run `composer update qiick/laravel-ai-conversations`. Then do every step below, also when the schema check passes: the check does not see renamed settings, the retention default or old workers.

1. **Configuration.** Rename the keys of an older published `config/ai-conversations.php` as the table under [Upgrading from a beta](#upgrading-from-a-beta) lists. Retention now defaults to 365 inactive days: set `ai-conversations.retention.days` to `null` to keep unlimited retention. Set `ai-conversations.participant_type` to the stored participant model or morph alias.
2. **Scheduler.** Replace any scheduled `ai-conversations:prune` with `ai-conversations:prune-conversations`, or leave `ai-conversations.retention.schedule` on. Preview the first run with `php artisan ai-conversations:prune-conversations --dry-run`. Several scheduler hosts need a shared cache.
3. **Accounts.** With the default Access policy, the users table needs a nullable `deactivated_at` column, as the fleet users schema has. Without it, every conversation access is denied, and `ai-conversations:check` does not inspect the users table: add the column with a product migration before the deploy and verify it yourself.
4. **Stop old workers.** Stop and drain web and queue workers that run an older build before you deploy: turn leases now use the `ai-conversations:v1:turn:` key and the store in `ai-conversations.lock.store`.
5. **Check.** Clear a cached configuration, rebuild it with the deployment settings and run `php artisan ai-conversations:check`. If it reports schema problems, the tables come from an earlier `develop`: follow [Upgrading from a beta](#upgrading-from-a-beta).
6. **Streamed approvals.** Pass every streamed tool-approval resume through `ConversationTurnService::wrapStream()`; an unwrapped stream with approval decisions is refused. Resumes through `prompt()` and queued `InvokeAgent` jobs need no change.
7. **Start workers.** Start web and queue workers with the new build only after the account column is in place and the configuration and schema checks pass.

From 1.0.0-rc.1 on, the context migration is frozen: later versions never edit it and add forward-only migrations instead.

## Upgrading from a beta

Upgrading to the 1.0 schema from a beta requires rebuilding disposable beta tables or adopting the updated schema in a host migration. Laravel records migration file names, so `php artisan migrate` will not replay a create migration from a beta.

1. Select the disposable beta database in the application's configuration.
   `php artisan migrate:fresh --seed` drops **every** table on that connection.
2. Run `php artisan migrate:fresh --seed` with the new package installed.
3. Run `php artisan ai-conversations:check` before serving traffic. It checks
   the writer schema, configuration and turn locks.

If the product owns populated tables, keep the data and bring the schema up
to date with product migrations. Add the composite `(organisation_id, conversation_id)` index and verify the columns and keys against the [reference schema](docs/reference-schema.md). Identify the writer's previous timestamp zone before converting existing SDK dates to UTC. Convert once, preserve the original instants, and leave context dates that already hold UTC unchanged.

| Earlier beta | 1.0 contract |
| --- | --- |
| `ai-conversations.retention_days` | `ai-conversations.retention.days`. Set it explicitly to `null` to preserve unlimited retention. |
| `ai-conversations.schedule_prune` | `ai-conversations.retention.schedule` |
| `ai-conversations:prune` | `ai-conversations:prune-conversations` |
| `ConversationExporterService::export($participant, $projection)` | `AiConversationsExporter::export($userId, $userPublicId, $publicIds, $organisationId)`. Export host metadata in the host orchestrator. |
| `ConversationPolicyContract::lockActor($actor)` | `lockActor($actor, $operation, $conversationPublicId)`, with a null conversation ID for creation. |
| `ConversationArtifactEraserContract::forget($conversationIds)` | `forget($conversations)` with `ConversationArtifactData` entries. |
| `ConversationChangedEvent::$publicId` and string action/status | `$conversationPublicId` and backed enums. Read `->value` when serializing them. |

Set `ai-conversations.participant_type` to the stored participant model or morph alias. The default Access adapter requires active user principals on the SDK connection. Stop and drain old turn workers before switching to the `ai-conversations:v1:turn:` key, then start workers running the new package. Clear build-time config cache, rebuild it with the deployment settings and run the deploy check.

## First beta adoption

Run the SDK migrations first. For a new installation, the package creates the context table on the SDK connection. Applications with a context table should disable the package migration and keep the original migration in their migration history. Add missing columns through an additive application migration.

Keep existing SDK IDs and public IDs. The package denies interactive access to legacy conversations lacking a context. Attribute those only if the host can prove their original organisation. Until then, they remain available to authorized subject export and erasure.

For an adoption rollback, restore the previous application build and its original scope logic. Retain the compatible context schema and rows. For a fresh installation, rolling back the package migration drops the context table and its public IDs. Keep a backup before using that rollback.
