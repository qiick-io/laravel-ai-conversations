# Public API

The following symbols and configuration keys are public in 0.1.x. A pre-1.0 minor may change them with an entry in UPGRADING.md.

- `Qiick\AiConversations\Contracts\ConversationArtifactEraserContract` (interface)
- `Qiick\AiConversations\Contracts\ConversationPolicyContract` (interface)
- `Qiick\AiConversations\Data\ConversationActorData` (class)
- `Qiick\AiConversations\Erasure\AiConversationsEraser` (class)
- `Qiick\AiConversations\Erasure\ErasureReport` (class)
- `Qiick\AiConversations\Events\ConversationChangedEvent` (class)
- `Qiick\AiConversations\Events\SubjectErasedEvent` (class)
- `Qiick\AiConversations\Export\ConversationExporterService` (class)
- `Qiick\AiConversations\Laravel\AiConversationsServiceProvider` (class)
- `Qiick\AiConversations\Models\ConversationContext` (class)
- `Qiick\AiConversations\Policies\AccessConversationPolicy` (class)
- `Qiick\AiConversations\Services\ConversationAccessService` (class)
- `Qiick\AiConversations\Services\ConversationLifecycleService` (class)
- `Qiick\AiConversations\Services\ConversationTurnService` (class)
- `Qiick\AiConversations\Testing\FakeConversationPolicy` (class)

## Configuration

| Key | Default | Contract |
| --- | --- | --- |
| ai-conversations.migrations_load | true | Loads the context migration. Reads AI_CONVERSATIONS_MIGRATIONS_LOAD. |
| ai-conversations.organisations_table | null | Optional UUID-keyed organisation table on the SDK connection when the migration runs. |
| ai-conversations.participant_type | App\\Models\\User | Subject class or morph alias used by the eraser. |
| ai-conversations.retention_days | null | Positive integer for maximum inactivity in days. Reads AI_CONVERSATIONS_RETENTION_DAYS. |
| ai-conversations.schedule_prune | true | Schedule pruning daily when retention is configured. |

The vendor:publish tags are ai-conversations-config and ai-conversations-migrations. The migration and all operations use ai.conversations.connection and the SDK's configured table names.

## Access, turns and lifecycle

A policy returns the current verified actor or null. The service checks that the morph type, participant key and organisation match a stored context. A legacy conversation without one is unavailable. Use find($participant, $publicOrSdkId) to resolve either ID into the SDK's model and visibleTo($participant) to build scoped lists. The SDK's own store methods continue to take SDK IDs. lockActor() runs inside a write transaction and must recheck the account and membership, sharing the host's deactivation lock.

ConversationTurnService::run($participant, $sdkId, $leaseSeconds, $turn) executes the callback for an active owner. A conflicting turn returns HTTP 409. It releases the lock on success and failure. A new conversation uses a null ID. wrapStream() keeps the lease while a lazy SDK stream is consumed. ConversationLifecycleService::deleteSelected() deletes only visible histories. ai-conversations:prune deletes inactive histories and aged legacy orphan messages in batches and supports --dry-run. Retention uses the SDK's updated_at.

ConversationChangedEvent fires after commit for creation, assistant turns, user deletion, and pruning. It carries the action, outcome and the public conversation and organisation UUIDs. The same fields, outcome and surface are logged. Applications can consume the event in a dedicated audit sink. SubjectErasedEvent contains only the aggregate ErasureReport.

To resume a conversation, resolve its public ID in the verified user's scope
before passing the SDK ID to the agent. Run the entire prompt and persistence
inside the lease. In this example, the host configures the agent and a lease
longer than its provider, tools and persistence timeouts.

```php
use Qiick\AiConversations\Services\ConversationAccessService;
use Qiick\AiConversations\Services\ConversationTurnService;

$conversation = app(ConversationAccessService::class)->find($participant, $publicId);
abort_if($conversation === null, 404);

$response = app(ConversationTurnService::class)->run(
    $participant,
    $conversation->id,
    $turnLeaseSeconds,
    fn () => $agent->continue($conversation->id, as: $participant)->prompt($prompt),
);
```

## Personal-data requests

ConversationExporterService::export($participant) returns an F37 store map with basis and rows. User messages are provided. Assistant replies, conversation titles and context records are observed. A host can provide an explicit projection of safe context metadata. Authenticate and authorize the request in the host before exporting.

AiConversationsEraser::erase() takes the fleet subject arguments and returns a report with toArray() and changed(). Both modes remove whole histories because free text may still identify the person. A global erasure includes legacy history and participant-owned orphan messages. An organisation-scoped erasure includes only histories attributed to that organisation. Dry-run returns the expected counts and emits no event. The host must deactivate the subject before calling a real erasure and serialize that step with new writes. A host may bind ConversationArtifactEraserContract to clean its conversation-keyed cache or schedule artifact cleanup after each committed deletion. Cleanup must be idempotent and use the host's durable retry mechanism for remote storage.

## Deprecation policy

Before 1.0, a minor may change a public contract with upgrade notes. After 1.0, deprecations announce a replacement and stay until the next major version.
