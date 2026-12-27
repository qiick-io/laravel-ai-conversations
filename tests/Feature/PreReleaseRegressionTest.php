<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StreamingAgent;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Promptable;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Storage\DatabaseConversationStore;
use Laravel\Ai\Streaming\Events\TextDelta;
use Qiick\AiConversations\Contracts\ConversationArtifactEraserContract;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\AiConversations\Data\ConversationActorData;
use Qiick\AiConversations\Enums\ConversationActionEnum;
use Qiick\AiConversations\Enums\ConversationOperationEnum;
use Qiick\AiConversations\Erasure\AiConversationsEraser;
use Qiick\AiConversations\Events\ConversationChangedEvent;
use Qiick\AiConversations\Events\SubjectErasedEvent;
use Qiick\AiConversations\Exceptions\ConversationTurnConflictException;
use Qiick\AiConversations\Export\AiConversationsExporter;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Services\ConversationAccessService;
use Qiick\AiConversations\Services\ConversationLifecycleService;
use Qiick\AiConversations\Services\ConversationTurnService;
use Qiick\AiConversations\Testing\FakeConversationPolicy;

beforeEach(function (): void {
    $this->owner = (object) ['id' => 130];
    $this->organisation = (string) Str::uuid7();
    $this->actor = ConversationActorData::forParticipant($this->owner, $this->organisation);
    $this->policy = new FakeConversationPolicy;
    $this->policy->current = $this->actor;
    app()->instance(ConversationPolicyContract::class, $this->policy);
    $this->store = app(ConversationStore::class);
    config(['ai-conversations.participant_type' => $this->actor->participantType]);
});

it('stores SDK and context dates in UTC and reads them correctly in a non-UTC host', function (): void {
    $originalZone = date_default_timezone_get();
    config(['app.timezone' => 'Europe/Rome']);
    date_default_timezone_set('Europe/Rome');

    try {
        $instant = Carbon::parse('2026-03-29T01:30:00Z');
        $this->travelTo($instant);
        $id = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'UTC example');
        $this->travel(2)->seconds();
        $userMessageId = $this->store->storeUserMessage($id, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Test'));

        $prompt = new AgentPrompt(Mockery::mock(Agent::class), 'Example', [], Mockery::mock(TextProvider::class), 'example');
        $paused = AgentResponse::fakeWithPendingApprovals([new PendingApproval('call', 'tool', [], 'Confirm')]);
        $paused->toolCalls->push(new ToolCall('call', 'tool', []));
        $assistantMessageId = $this->store->storeAssistantMessage($id, $this->actor->participantType, $this->actor->participantId, $prompt, $paused);
        $this->travel(2)->seconds();
        $this->store->storeApprovalResults($id, [new ToolResult('call', 'tool', [], 'Approved')]);

        $context = ConversationContext::query()->sole();
        expect($context->created_at?->getTimestamp())->toBe($instant->timestamp);
        $context->metadata = ['example' => true];
        $context->save();
        $sdkConversation = DB::table('agent_conversations')->sole();
        $userMessage = DB::table('agent_conversation_messages')->where('id', $userMessageId)->sole();
        $assistantMessage = DB::table('agent_conversation_messages')->where('id', $assistantMessageId)->sole();
        expect($sdkConversation->created_at)->toBe('2026-03-29 01:30:00')
            ->and($sdkConversation->updated_at)->toBe('2026-03-29 01:30:02')
            ->and($userMessage->created_at)->toBe('2026-03-29 01:30:02')
            ->and($userMessage->updated_at)->toBe('2026-03-29 01:30:02')
            ->and($assistantMessage->created_at)->toBe('2026-03-29 01:30:02')
            ->and($assistantMessage->updated_at)->toBe('2026-03-29 01:30:04')
            ->and($context->fresh()->getRawOriginal('updated_at'))->toBe('2026-03-29 01:30:04')
            ->and($this->store->paginateConversationMessages($id)->items()[0]->createdAt?->timestamp)->toBe($instant->timestamp + 2);

        $context->updated_at = Carbon::parse('2026-12-01T10:00:00+02:00');
        $context->save();
        expect($context->fresh()->getRawOriginal('updated_at'))->toBe('2026-12-01 08:00:00');
        $context->updated_at = (string) $instant->timestamp;
        $context->save();
        expect($context->fresh()->getRawOriginal('updated_at'))->toBe('2026-03-29 01:30:00');
    } finally {
        $this->travelBack();
        date_default_timezone_set($originalZone);
    }
});

it('commits deletion and emits its audit event ahead of failing host cleanup', function (): void {
    Event::fake([ConversationChangedEvent::class]);
    Exceptions::fake();
    $id = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Delete');
    $didAuditPrecedeCleanup = false;
    $artifacts = Mockery::mock(ConversationArtifactEraserContract::class);
    $artifacts->expects('forget')->andReturnUsing(function () use (&$didAuditPrecedeCleanup): never {
        $didAuditPrecedeCleanup = Event::dispatched(ConversationChangedEvent::class, fn ($event) => $event->action === ConversationActionEnum::Deleted)->isNotEmpty();

        throw new RuntimeException('Private host details');
    });
    app()->instance(ConversationArtifactEraserContract::class, $artifacts);

    expect(app(ConversationLifecycleService::class)->deleteSelected($this->owner, [$id]))->toBe(1)
        ->and(Conversation::query()->count())->toBe(0)
        ->and($didAuditPrecedeCleanup)->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), 'forget host conversation artifacts')
        && ! str_contains($exception->getMessage(), 'Private host details'));
});

it('returns committed erasure counts and emits the summary ahead of failing host cleanup', function (): void {
    Event::fake([SubjectErasedEvent::class]);
    Exceptions::fake();
    $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Erase');
    $didAuditPrecedeCleanup = false;
    $artifacts = Mockery::mock(ConversationArtifactEraserContract::class);
    $artifacts->expects('forget')->andReturnUsing(function () use (&$didAuditPrecedeCleanup): never {
        $didAuditPrecedeCleanup = Event::dispatched(SubjectErasedEvent::class)->isNotEmpty();

        throw new RuntimeException('Unavailable');
    });
    app()->instance(ConversationArtifactEraserContract::class, $artifacts);
    $eraser = app(AiConversationsEraser::class);
    $publicId = (string) Str::uuid7();

    expect($eraser->erase('130', $publicId, AiConversationsEraser::DELETE)->changed())->toBe(2)
        ->and($didAuditPrecedeCleanup)->toBeTrue();
    Event::assertDispatched(SubjectErasedEvent::class, fn ($event) => $event->report->changed() === 2);
    Exceptions::assertReported(RuntimeException::class);
    expect($eraser->erase('130', $publicId, AiConversationsEraser::DELETE)->changed())->toBe(0);
});

it('persists messages after a listener throws on committed creation', function (): void {
    Exceptions::fake();
    Event::listen(ConversationChangedEvent::class, fn () => throw new RuntimeException('Audit sink unavailable'));

    $id = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Create');
    $this->store->storeUserMessage($id, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Kept'));

    expect(ConversationContext::query()->sole()->conversation_id)->toBe($id)
        ->and(ConversationMessage::query()->sole()->content)->toBe('Kept');
    Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), 'dispatch the change event'));
});

it('bounds erasure bind lists regardless of the size of the subject history', function (): void {
    $timestamp = now('UTC');
    $total = 503;

    foreach (array_chunk(range(1, $total), 100) as $page) {
        DB::table('agent_conversations')->insert(array_map(fn (): array => [
            'id' => (string) Str::uuid7(), 'participant_type' => $this->actor->participantType, 'participant_id' => 130,
            'title' => 'Legacy', 'created_at' => $timestamp, 'updated_at' => $timestamp,
        ], $page));
    }

    $maxBindings = 0;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$maxBindings): void {
        $maxBindings = max($maxBindings, count($bindings));
    });
    $cleanupBatches = [];
    $artifacts = Mockery::mock(ConversationArtifactEraserContract::class);
    $artifacts->shouldReceive('forget')->andReturnUsing(function (array $identifiers) use (&$cleanupBatches): void {
        $cleanupBatches[] = $identifiers;
    });
    app()->instance(ConversationArtifactEraserContract::class, $artifacts);

    $report = app(AiConversationsEraser::class)->erase('130', (string) Str::uuid7(), AiConversationsEraser::DELETE);
    expect($report->changed())->toBe($total)
        ->and($maxBindings)->toBe(250)
        ->and(array_map(count(...), $cleanupBatches))->toBe([250, 250, 3])
        ->and($cleanupBatches[0][0]->conversationPublicId)->toBeNull()
        ->and($cleanupBatches[0][0]->organisationId)->toBeNull()
        ->and(Conversation::query()->count())->toBe(0);
});

it('refuses privacy operations and deploy validation for an unresolved participant type', function (): void {
    $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Keep');
    config(['ai-conversations.participant_type' => 'UnresolvedParticipantType']);
    $publicId = (string) Str::uuid7();

    expect(fn () => app(AiConversationsEraser::class)->erase('130', $publicId, AiConversationsEraser::DELETE))
        ->toThrow(InvalidArgumentException::class, 'ai-conversations.participant_type')
        ->and(fn () => app(AiConversationsExporter::class)->export('130', $publicId))
        ->toThrow(InvalidArgumentException::class, 'ai-conversations.participant_type')
        ->and(Conversation::query()->count())->toBe(1);
    $this->artisan('ai-conversations:check')
        ->expectsOutput('ai-conversations.participant_type must resolve to an existing class or morph alias.')->assertFailed();
});

it('matches a configured participant class or alias to the stored morph discriminator', function (string|int $alias): void {
    $previousMap = Relation::morphMap();
    Relation::morphMap([$alias => User::class], merge: false);

    try {
        (new DatabaseConversationStore)->storeConversation((string) $alias, 130, 'Mapped');
        config(['ai-conversations.participant_type' => User::class]);
        $publicId = (string) Str::uuid7();
        $export = app(AiConversationsExporter::class)->export('130', $publicId);
        expect(array_column($export['agent_conversations']['rows'], 'title'))->toBe(['Mapped']);

        config(['ai-conversations.participant_type' => (string) $alias]);
        expect(app(AiConversationsEraser::class)->erase('130', $publicId, AiConversationsEraser::DELETE)->changed())->toBe(1);
    } finally {
        Relation::morphMap($previousMap, merge: false);
    }
})->with(['conversation-member', 17]);

it('reports a database erasure failure with SQLSTATE and without SQL or subject bindings', function (): void {
    Exceptions::fake();
    $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Rollback');
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_starts_with($sql, 'delete') && str_contains($sql, 'agent_conversation_messages')) {
            throw new QueryException('test', 'delete private_sql where id = ?', ['private-subject'], new PDOException('test database failure', 23000));
        }
    });

    expect(fn () => app(AiConversationsEraser::class)->erase('130', (string) Str::uuid7(), AiConversationsEraser::DELETE))
        ->toThrow(RuntimeException::class, 'Could not erase AI conversations (SQLSTATE 23000).')
        ->and(ConversationContext::query()->count())->toBe(1);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Could not erase AI conversations (SQLSTATE 23000).'
        && $exception->getPrevious() === null);
});

it('exports and erases subject messages in foreign histories without exposing or removing the parent', function (): void {
    $raw = new DatabaseConversationStore;
    $foreign = $this->store->storeConversation($this->actor->participantType, 130, 'First organisation');
    $otherOrganisationId = (string) Str::uuid7();
    $otherOwner = (object) ['id' => 999];
    $this->policy->current = ConversationActorData::forParticipant($otherOwner, $otherOrganisationId);
    $other = $this->store->storeConversation($this->actor->participantType, 999, 'Private parent');
    $raw->storeUserMessage($other, $this->actor->participantType, 130, Agent::class, new UserMessage('Subject message'));
    $raw->storeUserMessage($other, $this->actor->participantType, 999, Agent::class, new UserMessage('Other message'));

    $publicId = (string) Str::uuid7();
    $exporter = app(AiConversationsExporter::class);
    $eraser = app(AiConversationsEraser::class);
    $export = $exporter->export('130', $publicId, organisationId: $otherOrganisationId);

    expect(array_keys($export))->toBe(array_keys($eraser->erase('130', $publicId, AiConversationsEraser::DELETE, organisationId: $otherOrganisationId, dryRun: true)->stores))
        ->and($export['agent_conversations']['rows'])->toBe([])
        ->and($export['agent_conversation_messages']['rows'])->toHaveCount(1)
        ->and($export['agent_conversation_messages']['rows'][0])->toMatchArray([
            'basis' => 'provided', 'conversation_id' => null, 'conversation_public_id' => null, 'content' => 'Subject message',
        ])
        ->and($exporter->export('130', $publicId, organisationId: $this->organisation)['agent_conversation_messages']['rows'])->toBe([])
        ->and($exporter->export('130', $publicId)['agent_conversation_messages']['rows'])->toHaveCount(1);
    expect($eraser->erase('130', $publicId, AiConversationsEraser::DELETE, organisationId: $otherOrganisationId)->changed())->toBe(1)
        ->and(ConversationMessage::query()->sole()->content)->toBe('Other message')
        ->and(Conversation::query()->find($foreign))->not->toBeNull()
        ->and(Conversation::query()->find($other))->not->toBeNull();
});

it('rejects organisation identifiers that are not canonical UUIDs at actor construction', function (string|int $organisationId): void {
    expect(fn () => new ConversationActorData($this->actor->participantType, 130, $organisationId))
        ->toThrow(InvalidArgumentException::class, 'The organisation ID must be a lowercase UUID.');
})->with([
    'upper case' => ['0193A5B0-7C1E-7B7A-8C1D-2F3A4B5C6D7E'],
    'integer' => [42],
    'ULID' => ['01JE8ZQ2K3M4N5P6Q7R8S9T0VW'],
]);

it('rejects participant keys that cannot round-trip through the SDK tables', function (): void {
    expect(fn () => new ConversationActorData($this->actor->participantType, 'non-numeric', $this->organisation))
        ->toThrow(InvalidArgumentException::class, 'The conversation participant key must be numeric.');
});

it('removes all scoped conversations and their messages during organisation offboarding', function (): void {
    Event::fake([ConversationChangedEvent::class]);
    $id = $this->store->storeConversation($this->actor->participantType, 130, 'Offboard');
    $this->store->storeUserMessage($id, $this->actor->participantType, 130, Agent::class, new UserMessage('Remove'));
    $context = ConversationContext::query()->sole();
    DB::table(ConversationContext::TABLE)->update(['schema_version' => 99]);

    $this->policy->current = ConversationActorData::forParticipant($this->owner, (string) Str::uuid7());
    $other = $this->store->storeConversation($this->actor->participantType, 130, 'Keep');
    $this->store->storeUserMessage($other, $this->actor->participantType, 130, Agent::class, new UserMessage('Keep'));
    $this->policy->current = null;
    $artifacts = Mockery::mock(ConversationArtifactEraserContract::class);
    $artifacts->expects('forget')->with(Mockery::on(fn (array $items): bool => count($items) === 1
        && $items[0]->conversationId === $id && $items[0]->conversationPublicId === $context->public_id
        && $items[0]->organisationId === $this->organisation));
    app()->instance(ConversationArtifactEraserContract::class, $artifacts);
    $lifecycle = app(ConversationLifecycleService::class);

    expect(fn () => $lifecycle->deleteForOrganisation('organisation-slug'))->toThrow(InvalidArgumentException::class)
        ->and($lifecycle->deleteForOrganisation($this->organisation))->toBe(1)
        ->and($lifecycle->deleteForOrganisation($this->organisation))->toBe(0)
        ->and(ConversationContext::query()->sole()->conversation_id)->toBe($other)
        ->and(ConversationMessage::query()->sole()->content)->toBe('Keep');
    Event::assertDispatched(ConversationChangedEvent::class, fn ($event) => $event->action === ConversationActionEnum::Deleted && $event->conversationPublicId === $context->public_id);
});

it('writes the current context version and refuses interactive access to unknown versions', function (): void {
    $id = $this->store->storeConversation($this->actor->participantType, 130, 'Version check');
    $this->store->storeUserMessage($id, $this->actor->participantType, 130, Agent::class, new UserMessage('Existing data'));
    $context = ConversationContext::query()->sole();
    expect($context->schema_version)->toBe(ConversationContext::SCHEMA_VERSION);
    DB::table(ConversationContext::TABLE)->update(['schema_version' => 99]);

    $access = app(ConversationAccessService::class);
    expect($access->find($this->owner, $id))->toBeNull()
        ->and($access->find($this->owner, $context->public_id))->toBeNull()
        ->and($this->store->conversationBelongsTo($id, $this->actor->participantType, 130))->toBeFalse()
        ->and(fn () => $this->store->getLatestConversationMessages($id, 1))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->store->storeUserMessage($id, $this->actor->participantType, 130, Agent::class, new UserMessage('Denied')))
        ->toThrow(AuthorizationException::class);
    $export = app(AiConversationsExporter::class)->export('130', (string) Str::uuid7(), organisationId: strtoupper($this->organisation));
    expect(array_column($export['agent_conversations']['rows'], 'id'))->toBe([$id])
        ->and(array_column($export['agent_conversation_messages']['rows'], 'content'))->toBe(['Existing data']);
});

it('passes the write operation and verified public ID to the host policy', function (): void {
    $guard = Mockery::mock(ConversationPolicyContract::class);
    $guard->shouldReceive('actor')->andReturn($this->actor);
    $guard->expects('lockActor')->with($this->actor, ConversationOperationEnum::Create)->twice();
    app()->instance(ConversationPolicyContract::class, $guard);
    $id = $this->store->storeConversation($this->actor->participantType, 130, 'Operations');
    $publicId = ConversationContext::query()->sole()->public_id;
    $otherId = $this->store->storeConversation($this->actor->participantType, 130, 'Second');
    $otherPublicId = ConversationContext::query()->where('conversation_id', $otherId)->sole()->public_id;
    $guard->expects('lockActor')->with($this->actor, ConversationOperationEnum::Approve, $publicId)
        ->andThrow(new AuthorizationException('Approver required'));
    expect(fn () => $this->store->storeApprovalResults($id, []))->toThrow(AuthorizationException::class, 'Approver required');
    $guard->expects('lockActor')->with($this->actor, ConversationOperationEnum::Delete, $publicId)->ordered();
    $guard->expects('lockActor')->with($this->actor, ConversationOperationEnum::Delete, $otherPublicId)->ordered();
    expect(app(ConversationLifecycleService::class)->deleteSelected($this->owner, [$otherId, $id, $publicId]))->toBe(2);
});

it('uses the configured cache store and a package-versioned lease key', function (): void {
    config(['cache.stores.turn_test' => ['driver' => 'array'], 'ai-conversations.lock.store' => 'turn_test']);
    $id = $this->store->storeConversation($this->actor->participantType, 130, 'Lock');
    $key = 'ai-conversations:v1:turn:'.$id;
    $defaultLease = Cache::lock($key, 60);
    $configuredLease = Cache::store('turn_test')->lock($key, 60);
    $turns = app(ConversationTurnService::class);

    expect($defaultLease->get())->toBeTrue()
        ->and($turns->run($this->owner, $id, 60, fn () => 'started'))->toBe('started')
        ->and($configuredLease->get())->toBeTrue()
        ->and(fn () => $turns->run($this->owner, $id, 60, fn () => null))->toThrow(ConversationTurnConflictException::class, 'An assistant turn is already running.');
    $defaultLease->release();
    $configuredLease->release();
});

it('authorizes a tool approval before the SDK resumes and runs the approved tools', function (): void {
    $id = $this->store->storeConversation($this->actor->participantType, 130, 'Approval');
    $publicId = ConversationContext::query()->sole()->public_id;
    $agent = new class implements Agent
    {
        use Promptable, RemembersConversations;

        public function instructions(): string
        {
            return 'Example';
        }
    };
    $provider = Mockery::mock(TextProvider::class);
    $resume = new AgentPrompt($agent->continue($id, as: $this->owner), '', [], $provider, 'example', approvalDecisions: Decisions::from(['call' => true]));
    $turn = new AgentPrompt($agent, 'Plain turn', [], $provider, 'example');

    $guard = Mockery::mock(ConversationPolicyContract::class);
    $guard->shouldReceive('actor')->andReturn($this->actor);
    $guard->expects('lockActor')->with($this->actor, ConversationOperationEnum::Approve, $publicId)->twice()
        ->andThrow(new AuthorizationException('Approver required'));
    app()->instance(ConversationPolicyContract::class, $guard);
    expect(fn () => event(new PromptingAgent('invocation', $resume)))->toThrow(AuthorizationException::class, 'Approver required')
        ->and(fn () => event(new StreamingAgent('invocation', $resume)))->toThrow(AuthorizationException::class, 'Approver required');
    event(new PromptingAgent('invocation', $turn));
    event(new PromptingAgent('invocation', new AgentPrompt(Mockery::mock(Agent::class), '', [], $provider, 'example', approvalDecisions: Decisions::from(['call' => true]))));
    event(new PromptingAgent('invocation', new AgentPrompt((clone $agent)->forUser($this->owner), '', [], $provider, 'example', approvalDecisions: Decisions::from(['call' => true]))));

    app()->instance(ConversationPolicyContract::class, $this->policy);
    event(new StreamingAgent('invocation', $resume));
    $this->policy->current = ConversationActorData::forParticipant($this->owner, (string) Str::uuid7());
    expect(fn () => event(new PromptingAgent('invocation', $resume)))->toThrow(AuthorizationException::class);
});

it('binds the replay of a new conversation stream to its first organisation', function (): void {
    $event = new TextDelta('event', 'message', 'New', 1);
    $raw = new StreamableAgentResponse('invocation', fn (): array => [$event], new Meta);
    $stream = app(ConversationTurnService::class)->wrapStream($this->owner, null, 60, $raw);
    expect(iterator_to_array($stream))->toBe([$event])->and(iterator_to_array($stream))->toBe([$event]);

    $this->policy->current = ConversationActorData::forParticipant($this->owner, (string) Str::uuid7());
    expect(fn () => iterator_to_array($stream))->toThrow(AuthorizationException::class);

    $this->policy->current = $this->actor;
    $id = $this->store->storeConversation($this->actor->participantType, 130, 'Stored during the stream');
    $stored = new StreamableAgentResponse('invocation', fn (): array => [$event], new Meta);
    $guarded = app(ConversationTurnService::class)->wrapStream($this->owner, null, 60, $stored);
    $guarded->withinConversation($id, $this->owner);
    expect(iterator_to_array($guarded))->toBe([$event]);
    expect(Cache::lock('ai-conversations:v1:turn:'.$id, 1)->get())->toBeTrue();
});
