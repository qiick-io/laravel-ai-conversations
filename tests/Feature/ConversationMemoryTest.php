<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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
use Laravel\Ai\Storage\DatabaseConversationStore;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\AiConversations\Data\ConversationActorData;
use Qiick\AiConversations\Events\ConversationChangedEvent;
use Qiick\AiConversations\Export\ConversationExporterService;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Services\ConversationAccessService;
use Qiick\AiConversations\Services\ConversationLifecycleService;
use Qiick\AiConversations\Services\ConversationTurnService;
use Qiick\AiConversations\Testing\FakeConversationPolicy;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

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
        'action' => 'created', 'publicId' => $context->public_id, 'organisationId' => $this->organisation, 'status' => 'succeeded',
    ]);
    Log::shouldHaveReceived('info')->once()->with('ai.conversation.created', [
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

    $this->policy->current = ConversationActorData::forParticipant($this->owner, 'invalid');
    expect($this->access->actor())->toBeNull();
    $this->policy->current = null;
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
    Event::assertDispatched(ConversationChangedEvent::class, fn (ConversationChangedEvent $event): bool => $event->action === 'turn' && $event->status === 'failed');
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
        expect(fn () => $turns->run($this->owner, $id, 90, fn () => null))->toThrow(ConflictHttpException::class);

        throw new RuntimeException('Turn failed.');
    }))->toThrow(RuntimeException::class, 'Turn failed.');
    expect($turns->run($this->owner, $id, 90, fn (): string => 'retried'))->toBe('retried');
    expect(Cache::lock('assistant-turn:'.$id, 1)->get())->toBeTrue();
});

it('exports provided and observed data including hidden legacy history and participant-owned orphans', function (): void {
    $id = $this->store->storeConversation($this->actor->participantType, $this->actor->participantId, 'Owned');
    $this->store->storeUserMessage($id, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Example prompt'));
    DB::table('agent_conversation_messages')->where('conversation_id', $id)->update(['steps' => '["secret"]']);
    $legacy = new DatabaseConversationStore;
    $legacyId = $legacy->storeConversation($this->actor->participantType, $this->actor->participantId, 'Legacy');
    $legacy->storeUserMessage($legacyId, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Legacy prompt'));
    $legacy->storeUserMessage((string) Str::uuid7(), $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Orphan prompt'));
    $legacy->storeUserMessage($id, $this->actor->participantType, $this->otherOwner->id, Agent::class, new UserMessage('Other owner'));
    $this->policy->current = null;

    $result = app(ConversationExporterService::class)->export($this->owner, fn (ConversationContext $context): array => ['approved_tools' => '[]']);
    expect(array_column($result['agent_conversations']['rows'], 'title'))->toBe(['Owned', 'Legacy'])
        ->and($result[ConversationContext::TABLE]['rows'][0]['approved_tools'])->toBe('[]')
        ->and($result[ConversationContext::TABLE]['rows'][0]['organisation_id'])->toBe($this->organisation)
        ->and(array_column($result['agent_conversation_messages']['rows'], 'content'))->toBe(['Example prompt', 'Legacy prompt', 'Orphan prompt'])
        ->and(array_column($result['agent_conversation_messages']['rows'], 'basis'))->toBe(['provided', 'provided', 'provided'])
        ->and(json_encode($result, JSON_THROW_ON_ERROR))->not->toContain('secret');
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
    Event::assertDispatched(ConversationChangedEvent::class, fn (ConversationChangedEvent $event): bool => $event->action === 'deleted' && $event->publicId === $toggledPublicId);
    expect(fn () => $this->store->storeUserMessage($toggled, $this->actor->participantType, $this->actor->participantId, Agent::class, new UserMessage('Late')))
        ->toThrow(AuthorizationException::class);

    $this->artisan('ai-conversations:prune')->expectsOutput('Conversation retention is disabled.')->assertSuccessful();
    config(['ai-conversations.retention_days' => '0']);
    $this->artisan('ai-conversations:prune')->expectsOutput('Set AI_CONVERSATIONS_RETENTION_DAYS to a positive integer or null.')->assertFailed();
    config(['ai-conversations.retention_days' => '7']);
    $this->artisan('ai-conversations:prune', ['--dry-run' => true])->expectsOutput('Would prune 3 conversations or orphan messages.')->assertSuccessful();
    expect(Conversation::query()->count())->toBe(3);
    $this->artisan('ai-conversations:prune')->expectsOutput('Pruned 3 conversations or orphan messages.')->assertSuccessful();
    expect(Conversation::query()->pluck('id')->all())->toBe([$fresh])
        ->and(ConversationContext::query()->pluck('conversation_id')->all())->toBe([$fresh])
        ->and(DB::table('agent_conversation_messages')->count())->toBe(0);
    Event::assertDispatched(ConversationChangedEvent::class, fn (ConversationChangedEvent $event): bool => $event->action === 'pruned');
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
    Cache::shouldReceive('lock')->once()->with('assistant-turn:'.$id, 120)->andReturn($lock);
    expect(fn () => $turns->run($this->owner, (string) Str::uuid7(), 120, fn () => null))->toThrow(AuthorizationException::class);
    expect(fn () => $turns->run($this->owner, $id, 120, fn () => null))->toThrow(AuthorizationException::class);
});
