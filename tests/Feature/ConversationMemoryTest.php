<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Contracts\PaginatesConversations;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Contracts\ResolvesPendingApprovals;
use Laravel\Ai\Contracts\VerifiesConversationOwnership;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Storage\DatabaseConversationStore;
use Laravel\Ai\Streaming\Events\TextDelta;
use Qiick\AiConversations\Contracts\ConversationArtifactEraserContract;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\AiConversations\Data\ConversationActorData;
use Qiick\AiConversations\Data\ConversationArtifactData;
use Qiick\AiConversations\Enums\ConversationActionEnum;
use Qiick\AiConversations\Enums\ConversationStatusEnum;
use Qiick\AiConversations\Erasure\AiConversationsEraser;
use Qiick\AiConversations\Events\ConversationChangedEvent;
use Qiick\AiConversations\Exceptions\ConversationTurnConflictException;
use Qiick\AiConversations\Export\AiConversationsExporter;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Services\ConversationAccessService;
use Qiick\AiConversations\Services\ConversationLifecycleService;
use Qiick\AiConversations\Services\ConversationTurnService;
use Qiick\AiConversations\Testing\FakeConversationPolicy;

beforeEach(function (): void {
    $this->owner = (object) ['id' => 130];
    $this->otherOwner = (object) ['id' => 131];
    $this->organisation = (string) Str::uuid7();
    $this->actor = ConversationActorData::forParticipant($this->owner, $this->organisation);
    $this->policy = new FakeConversationPolicy;
    $this->policy->current = $this->actor;
    app()->instance(ConversationPolicyContract::class, $this->policy);
    $this->store = app(ConversationStore::class);
    $this->access = app(ConversationAccessService::class);
});

it('creates an independent UUIDv7 context with UTC dates and emits only public IDs after commit', function (): void {
    Event::fake([ConversationChangedEvent::class]);
    Log::spy();
    Context::add('request_id', 'test-request-id');
    $this->travelTo(now()->setTimezone('Pacific/Auckland'));

    $id = DB::transaction(function (): string {
        $id = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Sensitive title');
        Event::assertNotDispatched(ConversationChangedEvent::class);

        return $id;
    });

    $context = ConversationContext::query()->sole();
    expect($context->conversation_id)->toBe($id)
        ->and($context->public_id)->not->toBe($id)
        ->and($context->public_id[14])->toBe('7')
        ->and($context->organisation_id)->toBe($this->organisation)
        ->and($context->schema_version)->toBe(1)
        ->and($context->metadata)->toBe([])
        ->and($context->getRawOriginal('created_at'))->toBe(now()->utc()->format('Y-m-d H:i:s'))
        ->and($context->getRawOriginal('updated_at'))->toBe($context->getRawOriginal('created_at'))
        ->and($this->access->find($this->owner, $context->public_id)?->getKey())->toBe($id)
        ->and($this->access->find($this->owner, $id)?->getKey())->toBe($id);
    Event::assertDispatched(ConversationChangedEvent::class, fn (ConversationChangedEvent $event): bool => (array) $event === [
        'action' => ConversationActionEnum::Created, 'conversationPublicId' => $context->public_id,
        'organisationId' => $this->organisation, 'status' => ConversationStatusEnum::Succeeded,
    ]);
    Log::shouldHaveReceived('info')->once()->with('ai.conversation.created', [
        'package' => 'qiick/laravel-ai-conversations', 'request_id' => 'test-request-id',
        'surface' => 'ai.conversations', 'status' => 'succeeded', 'public_id' => $context->public_id,
        'organisation_id' => $this->organisation,
    ]);
});

it('rolls back the SDK row when context insertion fails', function (): void {
    Event::fake([ConversationChangedEvent::class]);
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_starts_with($sql, 'insert') && str_contains($sql, ConversationContext::TABLE)) {
            throw new RuntimeException('Injected context failure.');
        }
    });

    expect(fn () => $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Failed'))
        ->toThrow(RuntimeException::class, 'Injected context failure.');
    expect(Conversation::query()->count())->toBe(0);
    Event::assertNotDispatched(ConversationChangedEvent::class);
});

it('keeps the visible perimeter when the caller adds an OR filter', function (): void {
    $own = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Own');
    $this->policy->current = ConversationActorData::forParticipant($this->otherOwner, $this->organisation);
    $foreign = $this->store->storeConversation($this->policy->current->participantType, $this->policy->current->participantId, 'Foreign');
    $legacy = (new DatabaseConversationStore)->storeConversation($this->actor->participantType, $this->actor->participantId, 'Legacy');
    $this->policy->current = $this->actor;

    expect($this->access->visibleTo($this->owner)->where('id', $own)->orWhere('id', $foreign)->orWhere('id', $legacy)->pluck('id')->all())->toBe([$own])
        ->and($this->access->visibleTo($this->otherOwner)->orWhere('id', $foreign)->count())->toBe(0)
        ->and($this->access->find($this->owner, $foreign))->toBeNull();

    $this->policy->current = null;
    expect($this->access->visibleTo($this->owner)->orWhereNotNull('id')->count())->toBe(0);
});

it('denies mismatched and anonymous participants and legacy history without a context', function (): void {
    $legacy = (new DatabaseConversationStore)->storeConversation($this->actor->participantType, $this->actor->participantId, 'Legacy');
    $id = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Current');
    $publicId = ConversationContext::query()->sole()->public_id;
    expect($this->access->visibleTo($this->owner)->pluck('id')->all())->toBe([$id])
        ->and($this->access->visibleTo($this->otherOwner)->count())->toBe(0)
        ->and($this->access->find($this->owner, strtoupper($publicId)))->toBeNull()
        ->and($this->store->conversationBelongsTo($legacy, $this->actor->participantType, $this->actor->participantId))->toBeFalse()
        ->and($this->store->conversationBelongsTo($id, $this->actor->participantType, $this->actor->participantId))->toBeTrue();

    expect(fn () => $this->store->storeConversation(null, null, 'Anonymous'))->toThrow(AuthorizationException::class);
    expect(fn () => $this->store->storeConversation('different morph', $this->actor->participantId, 'Other type'))->toThrow(AuthorizationException::class);
    expect(fn () => $this->store->storeConversation($this->actor->participantType, $this->otherOwner->id, 'Other user'))->toThrow(AuthorizationException::class);
    expect(fn () => $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Invalid ID', 'custom'))->toThrow(AuthorizationException::class);
    expect(fn () => $this->store->getLatestConversationMessages($legacy, 10))->toThrow(AuthorizationException::class);
    expect(fn () => $this->store->getLatestConversationMessages('invalid', 10))->toThrow(AuthorizationException::class);

    $this->policy->current = ConversationActorData::forParticipant($this->otherOwner, $this->organisation);
    expect(fn () => $this->store->getLatestConversationMessages($id, 10))->toThrow(AuthorizationException::class);
    expect($this->access->find($this->otherOwner, $publicId))->toBeNull();

    expect(fn () => ConversationActorData::forParticipant($this->owner, 'invalid'))->toThrow(InvalidArgumentException::class);
    $this->policy->current = null;
    expect($this->store->latestConversationId($this->actor->participantType, $this->actor->participantId, Agent::class))->toBeNull();
    expect($this->store->conversationBelongsTo($id, $this->actor->participantType, $this->actor->participantId))->toBeFalse();
    expect(fn () => $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'No perimeter'))
        ->toThrow(AuthorizationException::class);
});

it('delegates reads and approves only within the current perimeter', function (): void {
    $organisationB = (string) Str::uuid7();
    $idA = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Organisation A');
    $this->store->storeUserMessage($idA, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('A prompt'));
    $this->policy->current = ConversationActorData::forParticipant($this->owner, $organisationB);
    $idB = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Organisation B');
    $this->store->storeUserMessage($idB, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('B prompt'));
    expect($this->store)
        ->toBeInstanceOf(PaginatesConversations::class)
        ->toBeInstanceOf(ResolvesPendingApprovals::class)
        ->toBeInstanceOf(VerifiesConversationOwnership::class);
    expect($this->store->latestConversationId($this->actor->participantType, $this->actor->participantId, Agent::class))->toBe($idB)
        ->and($this->store->latestConversationId($this->actor->participantType, $this->otherOwner->id, Agent::class))->toBeNull()
        ->and($this->store->getLatestConversationMessages($idB, 10)->first()->content)->toBe('B prompt')
        ->and($this->store->paginateConversationMessages($idB, 1)->items()[0]->content)->toBe('B prompt')
        ->and($this->store->pendingApprovalsFor($idB))->toBe([]);
    $this->store->storeApprovalResults($idB, []);

    expect(fn () => $this->store->getLatestConversationMessages($idA, 10))->toThrow(AuthorizationException::class);
    expect(fn () => $this->store->paginateConversationMessages($idA))->toThrow(AuthorizationException::class);
    expect(fn () => $this->store->pendingApprovalsFor($idA))->toThrow(AuthorizationException::class);
    expect(fn () => $this->store->storeApprovalResults($idA, []))->toThrow(AuthorizationException::class);
    expect(fn () => $this->store->storeUserMessage($idA, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Replayed')))->toThrow(AuthorizationException::class);
    expect(fn () => $this->store->storeUserMessage($idB, $this->actor->participantType, $this->otherOwner->id, Agent::class, new UserMessage('Other')))->toThrow(AuthorizationException::class);

    $this->policy->current = $this->actor;
    expect($this->store->latestConversationId($this->actor->participantType, $this->actor->participantId, Agent::class))->toBe($idA);
    expect($this->store->latestConversationId($this->actor->participantType, $this->actor->participantId, self::class))->toBeNull();
});

it('writes failed responses without persisting provider exception text', function (): void {
    $id = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Example');
    Event::fake([ConversationChangedEvent::class]);
    $agent = Mockery::mock(Agent::class);
    $prompt = new AgentPrompt($agent, 'Example', [], Mockery::mock(TextProvider::class), 'example');
    $response = new AgentResponse('invocation', 'Example', new TextUsage, new Meta);
    $this->store->storeAssistantMessage($id, $this->actor->participantType, $this->actor->participantId, $prompt, $response, new RuntimeException('provider-key-example'));
    Event::assertDispatched(ConversationChangedEvent::class, fn (ConversationChangedEvent $event): bool => $event->action === ConversationActionEnum::Turn && $event->status === ConversationStatusEnum::Failed);
    $message = DB::table('agent_conversation_messages')->sole();
    expect($message->status)->toBe('failed')
        ->and($message->meta)->toContain('The assistant turn failed.')
        ->and($message->meta)->not->toContain('provider-key-example');

    $this->policy->current = null;
    expect(fn () => $this->store->storeAssistantMessage($id, $this->actor->participantType, $this->actor->participantId, $prompt, $response))->toThrow(AuthorizationException::class);
});

it('serializes turns and releases the lock even after a failure', function (): void {
    $id = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Example');
    $turns = app(ConversationTurnService::class);
    expect($turns->run($this->owner, null, 90, fn (): string => 'new'))->toBe('new');
    expect(fn () => $turns->run($this->otherOwner, null, 90, fn () => null))->toThrow(AuthorizationException::class);
    expect(fn () => $turns->run($this->owner, $id, 90, function () use ($id, $turns): void {
        expect(fn () => $turns->run($this->owner, $id, 90, fn () => null))->toThrow(ConversationTurnConflictException::class);

        throw new RuntimeException('Turn failed.');
    }))->toThrow(RuntimeException::class, 'Turn failed.');
    expect($turns->run($this->owner, $id, 1, fn (): string => 'retried'))->toBe('retried');
    expect(Cache::lock('ai-conversations:v1:turn:'.$id, 1)->get())->toBeTrue();
});

it('exports provided and observed data including hidden legacy history and participant-owned orphans', function (): void {
    $this->travelTo(now()->startOfSecond());
    $instant = now()->utc()->toRfc3339String();
    $id = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Owned');
    $this->store->storeUserMessage($id, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Example prompt'));
    DB::table('agent_conversation_messages')->where('conversation_id', $id)->update(['steps' => '["secret"]']);
    $legacy = new DatabaseConversationStore;
    $legacyId = $legacy->storeConversation($this->actor->participantType, $this->actor->participantId, 'Legacy');
    $answer = $legacy->storeUserMessage($legacyId, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Legacy answer'));
    DB::table('agent_conversation_messages')->where('id', $answer)->update(['role' => 'assistant']);
    $orphan = (string) Str::uuid7();
    $orphanMessage = $legacy->storeUserMessage($orphan, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Orphan prompt'));
    DB::table('agent_conversation_messages')->where('id', $orphanMessage)->update(['created_at' => null]);
    $legacy->storeUserMessage($id, 'foreign-morph', $this->actor->participantId, Agent::class, new UserMessage('Foreign morph'));
    $legacy->storeUserMessage($id, $this->actor->participantType, $this->otherOwner->id, Agent::class, new UserMessage('Other owner'));
    $this->policy->current = null;

    $context = ConversationContext::query()->sole();
    $context->metadata = ['private_metadata' => 'host-owned'];
    $context->save();
    config(['ai-conversations.participant_type' => $this->actor->participantType]);
    $exporter = app(AiConversationsExporter::class);
    $userPublicId = (string) Str::uuid7();
    $result = $exporter->export((string) $this->owner->id, $userPublicId);
    expect($result)->toBe([
        'agent_conversations' => ['basis' => 'observed', 'rows' => [
            ['id' => $id, 'conversation_public_id' => $context->public_id, 'title' => 'Owned', 'created_at' => $instant, 'updated_at' => $instant],
            ['id' => $legacyId, 'conversation_public_id' => null, 'title' => 'Legacy', 'created_at' => $instant, 'updated_at' => $instant],
        ]],
        ConversationContext::TABLE => ['basis' => 'observed', 'rows' => [[
            'conversation_id' => $id, 'public_id' => $context->public_id, 'organisation_id' => $this->organisation,
            'schema_version' => 1, 'created_at' => $instant, 'updated_at' => $instant,
        ]]],
        'agent_conversation_messages' => ['basis' => 'observed', 'rows' => [
            ['basis' => 'provided', 'conversation_id' => $id, 'conversation_public_id' => $context->public_id, 'role' => 'user', 'content' => 'Example prompt', 'created_at' => $instant],
            ['basis' => 'observed', 'conversation_id' => $legacyId, 'conversation_public_id' => null, 'role' => 'assistant', 'content' => 'Legacy answer', 'created_at' => $instant],
            ['basis' => 'provided', 'conversation_id' => $orphan, 'conversation_public_id' => null, 'role' => 'user', 'content' => 'Orphan prompt', 'created_at' => null],
        ]],
    ]);
    $scoped = $exporter->export((string) $this->owner->id, $userPublicId, organisationId: $this->organisation);
    expect(array_column($scoped['agent_conversations']['rows'], 'id'))->toBe([$id])
        ->and(array_column($scoped['agent_conversation_messages']['rows'], 'content'))->toBe(['Example prompt']);
});

it('deletes only visible histories and prunes expired legacy histories and orphans in batches', function (): void {
    Event::fake([ConversationChangedEvent::class]);
    $fresh = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Fresh');
    $toggled = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Delete');
    $toggledPublicId = ConversationContext::query()->where('conversation_id', $toggled)->sole()->public_id;
    $old = now()->subDays(10);
    $this->travelTo($old);
    $stale = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Stale');
    $this->store->storeUserMessage($stale, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Expired'));
    $raw = new DatabaseConversationStore;
    $legacy = $raw->storeConversation($this->actor->participantType, $this->actor->participantId, 'Legacy');
    $raw->storeUserMessage((string) Str::uuid7(), $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Orphan'));
    $this->travelBack();
    $lifecycle = app(ConversationLifecycleService::class);

    expect($lifecycle->deleteSelected($this->otherOwner, [$toggledPublicId]))->toBe(0)
        ->and($lifecycle->deleteSelected($this->owner, [$toggledPublicId, $legacy, 'invalid']))->toBe(1);
    Event::assertDispatched(ConversationChangedEvent::class, fn (ConversationChangedEvent $event): bool => $event->action === ConversationActionEnum::Deleted && $event->conversationPublicId === $toggledPublicId);
    expect(fn () => $this->store->storeUserMessage($toggled, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Late')))
        ->toThrow(AuthorizationException::class);

    config(['ai-conversations.retention.days' => null]);
    $this->artisan('ai-conversations:prune-conversations')->expectsOutput('Conversation retention is disabled.')->assertSuccessful();
    config(['ai-conversations.retention.days' => '0']);
    $this->artisan('ai-conversations:prune-conversations')->expectsOutput('ai-conversations.retention.days must be a positive integer or null.')->assertFailed();
    config(['ai-conversations.retention.days' => '7']);
    $this->artisan('ai-conversations:prune-conversations', ['--dry-run' => true])->expectsOutput('Would prune 3 conversations or orphan messages.')->assertSuccessful();
    expect(Conversation::query()->count())->toBe(3);
    $this->artisan('ai-conversations:prune-conversations')->expectsOutput('Pruned 3 conversations or orphan messages.')->assertSuccessful();
    expect(Conversation::query()->pluck('id')->all())->toBe([$fresh])
        ->and(ConversationContext::query()->pluck('conversation_id')->all())->toBe([$fresh])
        ->and(DB::table('agent_conversation_messages')->count())->toBe(0);
    Event::assertDispatched(ConversationChangedEvent::class, fn (ConversationChangedEvent $event): bool => $event->action === ConversationActionEnum::Pruned);
});

it('rechecks the perimeter after lock acquisition and releases the exact lease', function (): void {
    $id = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Example');
    $turns = app(ConversationTurnService::class);
    expect(fn () => $turns->run($this->owner, $id, 0, fn () => null))->toThrow(InvalidArgumentException::class);
    $lock = Mockery::mock(Lock::class);
    $lock->expects('get')->andReturnUsing(function (): bool {
        $this->policy->current = null;

        return true;
    });
    $lock->expects('release')->andReturn(true);
    $store = Mockery::mock(LockProvider::class);
    $store->expects('lock')->with('ai-conversations:v1:turn:'.$id, 120)->andReturn($lock);
    Cache::shouldReceive('store')->once()->with(null)->andReturn(Mockery::mock(['getStore' => $store]));
    expect(fn () => $turns->run($this->owner, (string) Str::uuid7(), 120, fn () => null))->toThrow(AuthorizationException::class);
    expect(fn () => $turns->run($this->owner, $id, 120, fn () => null))->toThrow(AuthorizationException::class);
});

it('keeps the stream lease through consumption and checks the owner again on replay', function (): void {
    $id = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Stream');
    $turns = app(ConversationTurnService::class);
    $beforeCalled = false;
    $delta = new TextDelta('event', 'message', 'First', 1);
    $raw = new StreamableAgentResponse('invocation', function () use ($id, $delta, &$beforeCalled): iterable {
        expect($beforeCalled)->toBeTrue();
        expect(Cache::lock('ai-conversations:v1:turn:'.$id, 1)->get())->toBeFalse();
        yield $delta;
    }, new Meta);
    $raw->withinConversation($id, $this->owner);
    $raw->userMessageId = 'user-message';
    $raw->assistantMessageId = 'assistant-message';
    $stream = $turns->wrapStream($this->owner, $id, 60, $raw, function () use (&$beforeCalled): void {
        $beforeCalled = true;
    });

    expect($stream->conversationId)->toBe($id)->and($beforeCalled)->toBeFalse();
    expect(iterator_to_array($stream))->toBe([$delta])
        ->and($stream->conversationId)->toBe($id)
        ->and($stream->userMessageId)->toBe('user-message')
        ->and($stream->assistantMessageId)->toBe('assistant-message');
    $this->policy->current = null;
    expect(fn () => iterator_to_array($stream))->toThrow(AuthorizationException::class);
    expect(Cache::lock('ai-conversations:v1:turn:'.$id, 1)->get())->toBeTrue();
});

it('records and reads real paused approvals and preserves default pagination', function (): void {
    $id = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Example');

    for ($index = 0; $index < 16; $index++) {
        $this->store->storeUserMessage($id, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Question '.$index));
    }

    expect($this->store->paginateConversationMessages($id)->items())->toHaveCount(15)
        ->and($this->store->paginateConversationMessages($id)->hasMorePages())->toBeTrue();
    Event::fake([ConversationChangedEvent::class]);
    $prompt = new AgentPrompt(Mockery::mock(Agent::class), 'Example', [], Mockery::mock(TextProvider::class), 'example');
    $approval = new PendingApproval('call', 'tool', ['value' => 'example'], 'Requires confirmation');
    $paused = AgentResponse::fakeWithPendingApprovals([$approval]);
    $paused->toolCalls->push(new ToolCall('call', 'tool', ['value' => 'example']));

    $this->store->storeAssistantMessage($id, $this->actor->participantType, $this->actor->participantId, $prompt, $paused);
    expect($this->store->pendingApprovalsFor($id)[0]->id)->toBe('call');
    Event::assertDispatched(ConversationChangedEvent::class, fn (ConversationChangedEvent $event): bool => $event->status === ConversationStatusEnum::Paused);
    $this->store->storeApprovalResults($id, [new ToolResult('call', 'tool', ['value' => 'example'], 'private result')]);
    Event::assertDispatched(ConversationChangedEvent::class, fn (ConversationChangedEvent $event): bool => $event->action === ConversationActionEnum::Approval && $event->conversationPublicId === ConversationContext::query()->sole()->public_id);
    $this->travel(1)->seconds();
    $this->store->storeAssistantMessage($id, $this->actor->participantType, $this->actor->participantId, $prompt, new AgentResponse('invocation', 'Done', new TextUsage, new Meta));
    Event::assertDispatched(ConversationChangedEvent::class, fn (ConversationChangedEvent $event): bool => $event->status === ConversationStatusEnum::Completed);
});

it('runs the host write guard before creating, writing or deleting history', function (): void {
    $id = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Example');
    $guard = Mockery::mock(ConversationPolicyContract::class);
    $guard->shouldReceive('actor')->andReturn($this->actor);
    $guard->shouldReceive('lockActor')->andThrow(new AuthorizationException('Locked out'));
    app()->instance(ConversationPolicyContract::class, $guard);

    expect($this->store->getLatestConversationMessages($id, 10))->toHaveCount(0);
    expect(fn () => $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'New'))->toThrow(AuthorizationException::class, 'Locked out');
    expect(fn () => $this->store->storeUserMessage($id, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Revoked')))
        ->toThrow(AuthorizationException::class, 'Locked out');
    expect(fn () => app(ConversationLifecycleService::class)->deleteSelected($this->owner, [$id]))->toThrow(AuthorizationException::class, 'Locked out');
    expect(Conversation::query()->count())->toBe(1);
});

it('validates canonical UUIDs before issuing a context query', function (): void {
    expect(ConversationAccessService::isCanonicalUuid('AAAAAAAA-AAAA-4AAA-AAAA-AAAAAAAAAAAA'))->toBeFalse()
        ->and(ConversationAccessService::isCanonicalUuid('aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa'))->toBeTrue()
        ->and(ConversationAccessService::isCanonicalUuid('aaaaaaaa-aaaa-zaaa-aaaa-aaaaaaaaaaaa'))->toBeFalse();
    DB::connection()->enableQueryLog();
    expect($this->access->find($this->owner, 'invalid'))->toBeNull()
        ->and(DB::connection()->getQueryLog())->toBe([]);
    DB::connection()->disableQueryLog();
});

it('forgets host artifacts only for histories whose deletion commits', function (): void {
    $id = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Example');
    $erasure = Mockery::mock(ConversationArtifactEraserContract::class);
    $context = ConversationContext::query()->sole();
    $erasure->expects('forget')->with(Mockery::on(fn (array $conversations): bool => $conversations == [
        new ConversationArtifactData($id, $context->public_id, $this->organisation),
    ]))->once();
    app()->instance(ConversationArtifactEraserContract::class, $erasure);
    $lifecycle = app(ConversationLifecycleService::class);
    expect($lifecycle->deleteSelected($this->otherOwner, [$id]))->toBe(0);
    DB::beginTransaction();
    expect($lifecycle->deleteSelected($this->owner, [$id]))->toBe(1);
    DB::rollBack();
    expect(Conversation::query()->find($id))->not->toBeNull();
    expect($lifecycle->deleteSelected($this->owner, [$id]))->toBe(1);
    expect(Conversation::query()->find($id))->toBeNull();
});

it('scopes erasure to its normalized organisation and includes owned orphans only in a global erasure', function (): void {
    config(['ai-conversations.participant_type' => $this->actor->participantType]);
    $id = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Scoped history');
    $raw = new DatabaseConversationStore;
    $legacy = $raw->storeConversation($this->actor->participantType, $this->actor->participantId, 'Legacy history');
    $raw->storeUserMessage($legacy, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Legacy message'));
    $orphan = (string) Str::uuid7();
    $raw->storeUserMessage($orphan, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Orphan message'));
    $raw->storeUserMessage((string) Str::uuid7(), $this->actor->participantType, $this->otherOwner->id, Agent::class, new UserMessage('Other orphan'));
    $raw->storeUserMessage((string) Str::uuid7(), 'different morph', $this->actor->participantId, Agent::class, new UserMessage('Other morph'));

    $eraser = app(AiConversationsEraser::class);
    $userId = (string) $this->owner->id;
    $userPublicId = (string) Str::uuid7();

    expect($eraser->erase($userId, $userPublicId, AiConversationsEraser::DELETE, organisationId: strtoupper($this->organisation))->changed())->toBe(2)
        ->and(Conversation::query()->find($id))->toBeNull()
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $orphan)->exists())->toBeTrue();
    expect($eraser->erase($userId, $userPublicId, AiConversationsEraser::DELETE, dryRun: true)->changed())->toBe(3)
        ->and(Conversation::query()->find($legacy))->not->toBeNull()
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $orphan)->exists())->toBeTrue();
    expect($eraser->erase($userId, $userPublicId, AiConversationsEraser::DELETE)->changed())->toBe(3)
        ->and(DB::table('agent_conversation_messages')->count())->toBe(2);
    expect(fn () => $eraser->erase('invalid', $userPublicId, AiConversationsEraser::DELETE))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $eraser->erase($userId, $userPublicId, AiConversationsEraser::DELETE, organisationId: 'invalid'))->toThrow(InvalidArgumentException::class);
});

it('streams a new conversation without an existing lease or before callback', function (): void {
    $event = new TextDelta('event', 'message', 'New', 1);
    $raw = new StreamableAgentResponse('invocation', fn (): array => [$event], new Meta);
    $stream = app(ConversationTurnService::class)->wrapStream($this->owner, null, 60, $raw);
    expect(iterator_to_array($stream))->toBe([$event]);
});
