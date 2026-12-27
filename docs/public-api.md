# Public API

The following symbols and configuration keys define the 1.x contract from the first 1.0 release candidate. Pre-release changes are listed in [UPGRADING.md](../UPGRADING.md).

- `Qiick\AiConversations\Contracts\ConversationArtifactEraserContract` (interface)
- `Qiick\AiConversations\Contracts\ConversationPolicyContract` (interface)
- `Qiick\AiConversations\Data\ConversationActorData` (class)
- `Qiick\AiConversations\Data\ConversationArtifactData` (class)
- `Qiick\AiConversations\Enums\ConversationActionEnum` (enum)
- `Qiick\AiConversations\Enums\ConversationOperationEnum` (enum)
- `Qiick\AiConversations\Enums\ConversationStatusEnum` (enum)
- `Qiick\AiConversations\Erasure\AiConversationsEraser` (class)
- `Qiick\AiConversations\Erasure\ErasureReport` (class)
- `Qiick\AiConversations\Events\ConversationChangedEvent` (class)
- `Qiick\AiConversations\Events\SubjectErasedEvent` (class)
- `Qiick\AiConversations\Exceptions\ConversationTurnConflictException` (class)
- `Qiick\AiConversations\Export\AiConversationsExporter` (class)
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
| ai-conversations.participant_type | App\\Models\\User | Existing participant class or registered morph alias used by export and erasure. |
| ai-conversations.retention.days | 365 | Inactivity in days. Accepts a positive integer or null to disable pruning. Reads AI_CONVERSATIONS_RETENTION_DAYS. |
| ai-conversations.retention.schedule | true | Schedules daily pruning when retention is enabled. |
| ai-conversations.lock.store | null | Laravel cache store name supporting atomic locks. Null uses the default store. |

The `vendor:publish` tags are `ai-conversations-config` and `ai-conversations-migrations`. The migration and operations use `ai.conversations.connection` and the SDK's configured table names. Invalid configuration reports the full key at boot. Run `ai-conversations:check` after applying migrations.

## Access, turns and lifecycle

A policy implements `ConversationPolicyContract`: `actor(): ?ConversationActorData` and `lockActor(ConversationActorData $actor, ConversationOperationEnum $operation, ?string $conversationPublicId = null): void`. The package calls `actor()` on every access, so it must read the current request or job scope and cache nothing across them. `lockActor()` throws to refuse a write. Build the actor with `ConversationActorData::forParticipant($user, $organisationId)` or `new ConversationActorData($morphType, $key, $organisationId)`; the morph type is the SDK's `Conversation::participantType($user)`. Its participant key must be numeric, and the organisation ID must be a lowercase UUID. Establish the verified scope using that immutable ID. In host tests, bind `FakeConversationPolicy` and set its public `current` actor; with a null actor it refuses everything. The default `AccessConversationPolicy` accepts verified Access web actors backed by an active user principal for that organisation. It reads the account's nullable `deactivated_at` column and denies access when the account table has no such column.

`ConversationAccessService` exposes `actor()`, `authorizeActor()`, `find($participant, $publicOrSdkId)` and `visibleTo($participant)`. These methods require the verified morph type, participant key and organisation to match the stored context. The builder from `visibleTo()` applies that perimeter as a scope, so filters the caller adds, `orWhere()` included, only narrow it. Pass the resolved SDK ID to the SDK.

`lockActor()` runs inside a write transaction and receives the operation and the verified conversation public ID, or null for creation. Recheck account activation and membership under the same locks the host uses for deactivation. The default Access adapter locks the user row first and the matching Access user principal second, on the SDK connection. The owner and organisation determine read scope throughout 1.x. Hosts can restrict writes by operation or public conversation ID.

A host adapter can delegate account and principal locking to Access before checking product-specific write permissions. Bind the adapter to `ConversationPolicyContract::class` in the host provider.

The SDK runs approved tools before it stores their results. The package therefore calls `lockActor()` with `Approve` before any approved tool runs, for agents that remember conversations through the SDK trait or only its `RemembersConversations` contract, and again when the results are stored. An exception from the adapter stops the resume.

- `prompt()`, also from a queued `InvokeAgent` job, is checked when the SDK dispatches `PromptingAgent`, in the step that reads the history. A queued job must restore the actor's scope first, as shown below.
- `stream()` reads the history when it is called but starts only when it is iterated. Pass a streamed resume through `ConversationTurnService::wrapStream()`: the check uses the conversation the SDK captured for that stream's own invocation, even if the agent continues another conversation before iteration. An unwrapped streamed resume is refused, and so is a resume without a stored conversation to approve in.

A host that fakes events with `Event::fake()` also disables this check in its tests.

```php
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\AiConversations\Data\ConversationActorData;
use Qiick\AiConversations\Enums\ConversationOperationEnum;
use Qiick\AiConversations\Policies\AccessConversationPolicy;

final readonly class HostConversationPolicy implements ConversationPolicyContract
{
    public function __construct(private AccessConversationPolicy $access) {}

    public function actor(): ?ConversationActorData
    {
        return $this->access->actor();
    }

    public function lockActor(ConversationActorData $actor, ConversationOperationEnum $operation, ?string $conversationPublicId = null): void
    {
        $this->access->lockActor($actor, $operation, $conversationPublicId);

        if ($operation === ConversationOperationEnum::Approve
            && ! Gate::allows('approve-assistant-tools', $conversationPublicId)) {
            throw new AuthorizationException('Tool approval is unavailable.');
        }
    }
}
```

`ConversationTurnService::run($participant, $sdkId, $leaseSeconds, $turn)` holds the lease through provider calls, tools and persistence. Use a null SDK ID for a new conversation and `wrapStream()` for a lazy stream. `wrapStream()` refuses a stream whose SDK conversation differs from the given ID. A wrapped stream is bound to the organisation of its first iteration. For a new conversation the SDK shows a provisional ID before it stores the conversation: the first iteration runs without a turn lease, and a replay after the SDK stored the conversation takes the lease and checks it like an existing one. A competing turn throws `ConversationTurnConflictException`, which renders as HTTP 409. The store must support atomic locks and share the same lock namespace across all web and queue workers. Size the lease longer than the longest allowed complete turn, including provider, tool and persistence timeouts. Set job and request timeouts below the lease.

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

For a queue handler, serialize the actor's public ID, the organisation UUID and the conversation public ID. Reload the user and organisation in the handler and authorize it to reconstruct the verified scope. With Access, use a scoped frame around the lookup and turn. Resolve the prompt or other work item inside that scope.

```php
$accessContext = app(\Qiick\Access\Laravel\AccessContext::class);
$teams = app(\Qiick\Access\Contracts\TeamContextContract::class);
$previousTeam = $teams->currentId();
$teams->switchTo($organisationId);
$accessContext->push(new \Qiick\Access\Data\ActorContextData(\Qiick\Access\Enums\ActorKindEnum::WebSession, $verifiedParticipant));

try {
    $conversation = $conversationAccess->find($verifiedParticipant, $conversationPublicId);
    abort_if($conversation === null, 404);

    $turns->run($verifiedParticipant, $conversation->id, $leaseSeconds, $runVerifiedTurn);
} finally {
    $accessContext->pop();
    $teams->switchTo($previousTeam);
}
```

`ConversationLifecycleService` exposes `deleteSelected($participant, $ids)` and `deleteForOrganisation($organisationId)`. Both return the number of deleted histories. `deleteSelected()` accepts public or SDK IDs and silently skips IDs outside the actor's scope. `deleteForOrganisation()` authorizes nothing itself and takes a lowercase UUID. The host authorizes organisation offboarding and stops and drains writes before calling `deleteForOrganisation()`. Call it before deleting the organisation row so SDK message rows and host artifact references are handled. For a permanent user deletion, deactivate first, run the product's erasure orchestrator, then delete the account.

`ai-conversations:prune-conversations` deletes histories idle beyond their UTC SDK `updated_at` and aged orphan messages. Use `--dry-run` to preview counts.

### Lifecycle audit

`ConversationChangedEvent` fires after commit for actions `created`, `deleted`, `pruned`, `turn` and `approval`. It carries the action and status enums, `conversationPublicId` and `organisationId`. Approval events identify a persisted decision without exposing tool arguments or results. Status values are `succeeded`, `completed`, `paused` and `failed`. `SubjectErasedEvent` contains the aggregate `ErasureReport`.

The corresponding `ai.conversation.<action>` log uses `package`, `request_id` (when available in Laravel Context), `surface`, `status`, `public_id` and `organisation_id`. Package audit callbacks are registered before host artifact cleanup. Exceptions raised by audit or cleanup callbacks are reported without host exception text and leave the committed result intact.

## Personal-data requests

`AiConversationsExporter::export($userId, $userPublicId, $publicIds = [], $organisationId = null)` returns a JSON-encodable map using the same store names as erasure. Each store has `basis` and `rows`. User messages have row basis `provided`. Assistant messages, conversation titles and context records use `observed`. UTC dates are RFC 3339 strings or null. Authorize the request in the host before exporting. A user model instance is unnecessary.

`AiConversationsEraser::erase($userId, $userPublicId, $mode, $publicIds = [], $identifiers = [], $organisationId = null, $dryRun = false)` takes the fleet subject arguments: the numeric user key as a string, the user's public UUID, `AiConversationsEraser::DELETE` or `AiConversationsEraser::ANONYMISE`, other public UUIDs, non-empty identifiers and an optional organisation UUID. It selects by the user key and `ai-conversations.participant_type`. Invalid arguments throw `InvalidArgumentException`; a database failure throws a `RuntimeException` that names only the SQLSTATE. It returns an `ErasureReport` with `toArray()` and `changed()`, with counts per SDK table and context table, and dispatches `SubjectErasedEvent` after commit for a real run. Both modes remove whole owned histories because free text can still identify the subject after unlinking. Export and erasure also include messages attributed to the subject in other histories. Export omits the foreign parent identifiers. A global request includes unattributed legacy histories and subject-owned orphan messages. An organisation-scoped request selects records positively attributed by context to that organisation. Dry-run returns the expected counts without writes or events. The host deactivates the subject before a real run and serializes that step with new writes.

Bind `ConversationArtifactEraserContract` to clean conversation-keyed host artifacts. The hook receives batches of `ConversationArtifactData` after commit, including the SDK ID, public ID and organisation ID. Legacy histories can have null public and organisation IDs. Make cleanup idempotent and use the host's durable retry mechanism for remote storage. Hosts also provide subject-access data outside the safe package export, as described in the [privacy inventory](dependencies.md#export-and-erasure).

## Deprecation policy

After the 1.0 contract freezes, deprecations announce a replacement and remain available until the next major version. Adding a method to an application-implemented `*Contract` is a breaking change and requires a major version. Package classes and methods marked `@internal` are outside the public contract.
