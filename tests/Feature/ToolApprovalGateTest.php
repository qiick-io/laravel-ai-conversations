<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Jobs\InvokeAgent;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\TextDelta;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\AiConversations\Data\ConversationActorData;
use Qiick\AiConversations\Enums\ConversationOperationEnum;
use Qiick\AiConversations\Exceptions\ConversationTurnConflictException;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Services\ConversationLifecycleService;
use Qiick\AiConversations\Services\ConversationStreamBindingService;
use Qiick\AiConversations\Services\ConversationTurnService;
use Qiick\AiConversations\Tests\Support\Approvals\ContractApprovalAgent;
use Qiick\AiConversations\Tests\Support\Approvals\CountingApprovalTool;
use Qiick\AiConversations\Tests\Support\Approvals\RememberingApprovalAgent;

/*
 * These tests run the real SDK with its fake provider: the provider asks for the
 * approval-gated tool, the SDK pauses and stores the turn, and a resume with an
 * approval decision runs the tool. The counter shows whether the tool really ran.
 */

beforeEach(function (): void {
    config(['ai.conversations.generate_title' => false]);
    CountingApprovalTool::$runs = 0;
    $this->owner = (object) ['id' => 130];
    $this->actor = ConversationActorData::forParticipant($this->owner, (string) Str::uuid7());
    $this->policy = new class implements ConversationPolicyContract
    {
        public ?ConversationActorData $current = null;

        /** @var list<string> */
        public array $deniedApprovals = [];

        public function actor(): ?ConversationActorData
        {
            return $this->current;
        }

        public function lockActor(ConversationActorData $actor, ConversationOperationEnum $operation, ?string $conversationPublicId = null): void
        {
            if ($this->current != $actor || ($operation === ConversationOperationEnum::Approve && in_array($conversationPublicId, $this->deniedApprovals, true))) {
                throw new AuthorizationException('Approval refused.');
            }
        }
    };
    $this->policy->current = $this->actor;
    app()->instance(ConversationPolicyContract::class, $this->policy);
    $this->pause = function (Agent $agent): string {
        $agent::fake([new ToolCall('call-1', 'counting_tool', []), 'Done.']);
        $paused = $agent->forUser($this->owner)->prompt('Run the tool');
        expect($paused->hasPendingApprovals())->toBeTrue()->and(CountingApprovalTool::$runs)->toBe(0);

        return (string) $paused->conversationId;
    };
    $this->publicId = fn (string $conversationId): string => ConversationContext::query()->where('conversation_id', $conversationId)->sole()->public_id;
});

dataset('remembering agents', [
    'trait' => fn (): Agent => new RememberingApprovalAgent,
    'contract only' => fn (): Agent => new ContractApprovalAgent,
]);

it('runs an approved tool through prompt() only when the policy allows the approval', function (Agent $agent): void {
    $id = ($this->pause)($agent);
    $this->policy->deniedApprovals = [($this->publicId)($id)];
    expect(fn () => $agent->continue($id, as: $this->owner)->prompt(Decisions::from(['call-1' => true])))
        ->toThrow(AuthorizationException::class, 'Approval refused.');
    expect(CountingApprovalTool::$runs)->toBe(0);

    $this->policy->deniedApprovals = [];
    $agent->continue($id, as: $this->owner)->prompt(Decisions::from(['call-1' => true]));
    expect(CountingApprovalTool::$runs)->toBe(1);
})->with('remembering agents');

it('runs an approved tool through a fully consumed wrapped stream only when the policy allows the approval', function (Agent $agent): void {
    $id = ($this->pause)($agent);
    $turns = app(ConversationTurnService::class);
    $this->policy->deniedApprovals = [($this->publicId)($id)];
    $denied = $turns->wrapStream($this->owner, $id, 60, $agent->continue($id, as: $this->owner)->stream(Decisions::from(['call-1' => true])));
    expect(fn () => iterator_to_array($denied))->toThrow(AuthorizationException::class, 'Approval refused.');
    expect(CountingApprovalTool::$runs)->toBe(0)->and(Cache::lock('ai-conversations:v1:turn:'.$id, 1)->get())->toBeTrue();
    Cache::lock('ai-conversations:v1:turn:'.$id)->forceRelease();

    $unwrapped = $agent->continue($id, as: $this->owner)->stream(Decisions::from(['call-1' => true]));
    expect(fn () => iterator_to_array($unwrapped))->toThrow(AuthorizationException::class, 'Wrap a streamed tool approval');
    expect(CountingApprovalTool::$runs)->toBe(0);

    $this->policy->deniedApprovals = [];
    iterator_to_array($turns->wrapStream($this->owner, $id, 60, $agent->continue($id, as: $this->owner)->stream(Decisions::from(['call-1' => true]))));
    expect(CountingApprovalTool::$runs)->toBe(1);
})->with('remembering agents');

it('checks the conversation the SDK captured for a stream, not the agent changed before iteration', function (): void {
    $agent = new RememberingApprovalAgent;
    $captured = ($this->pause)($agent);
    $other = ($this->pause)(new RememberingApprovalAgent);
    $this->policy->deniedApprovals = [($this->publicId)($captured)];
    $stream = app(ConversationTurnService::class)->wrapStream($this->owner, $captured, 60, $agent->continue($captured, as: $this->owner)->stream(Decisions::from(['call-1' => true])));
    $agent->continue($other, as: $this->owner);

    expect(fn () => iterator_to_array($stream))->toThrow(AuthorizationException::class, 'Approval refused.');
    expect(CountingApprovalTool::$runs)->toBe(0)
        ->and(fn () => app(ConversationTurnService::class)->wrapStream($this->owner, $other, 60, (new RememberingApprovalAgent)->continue($captured, as: $this->owner)->stream('Hello')))
        ->toThrow(AuthorizationException::class);
});

it('runs an approved tool from a queued InvokeAgent job only within the restored scope', function (Agent $agent): void {
    $id = ($this->pause)($agent);
    $job = fn (): InvokeAgent => new InvokeAgent($agent->continue($id, as: $this->owner), Decisions::from(['call-1' => true]));

    $this->policy->current = null;
    expect(fn () => $job()->handle())->toThrow(AuthorizationException::class);
    $this->policy->current = $this->actor;
    $this->policy->deniedApprovals = [($this->publicId)($id)];
    expect(fn () => $job()->handle())->toThrow(AuthorizationException::class, 'Approval refused.');
    expect(CountingApprovalTool::$runs)->toBe(0);

    $this->policy->deniedApprovals = [];
    $job()->handle();
    expect(CountingApprovalTool::$runs)->toBe(1);
})->with('remembering agents');

it('streams a new remembered conversation and binds its replay to the stored conversation and organisation', function (): void {
    RememberingApprovalAgent::fake(['Hello there.']);
    $raw = (new RememberingApprovalAgent)->forUser($this->owner)->stream('Hello');
    $provisional = $raw->conversationId;
    $stream = app(ConversationTurnService::class)->wrapStream($this->owner, null, 60, $raw);

    expect($provisional)->not->toBeNull()
        ->and(Conversation::query()->whereKey($provisional)->exists())->toBeFalse();
    $events = iterator_to_array($stream);
    expect($events)->not->toBe([])
        ->and($stream->conversationId)->toBe($provisional)
        ->and(Conversation::query()->whereKey($provisional)->exists())->toBeTrue()
        ->and(iterator_to_array($stream))->toBe($events);

    Cache::lock('ai-conversations:v1:turn:'.$provisional, 60)->get();
    expect(fn () => iterator_to_array($stream))->toThrow(ConversationTurnConflictException::class);
    Cache::lock('ai-conversations:v1:turn:'.$provisional)->forceRelease();

    $this->policy->current = ConversationActorData::forParticipant($this->owner, (string) Str::uuid7());
    expect(fn () => iterator_to_array($stream))->toThrow(AuthorizationException::class);
});

it('does not check the approval for a plain turn on a conversation whose approval is refused', function (Agent $agent): void {
    $id = ($this->pause)($agent);
    $this->policy->deniedApprovals = [($this->publicId)($id)];
    $agent::fake(['Plain answer.']);

    expect($agent->continue($id, as: $this->owner)->prompt('Something else')->text)->toBe('Plain answer.')
        ->and(CountingApprovalTool::$runs)->toBe(0);
})->with('remembering agents');

it('takes the lease of the conversation a wrapped stream really continues', function (): void {
    $id = ($this->pause)(new RememberingApprovalAgent);
    $leaseIsHeld = fn (): bool => ! Cache::lock('ai-conversations:v1:turn:'.$id, 1)->get();
    $continued = new StreamableAgentResponse('invocation', function () use ($leaseIsHeld): iterable {
        expect($leaseIsHeld())->toBeTrue();
        yield new TextDelta('event', 'message', 'Continued', 1);
    }, new Meta);
    $continued->withinConversation($id, $this->owner);
    iterator_to_array(app(ConversationTurnService::class)->wrapStream($this->owner, null, 60, $continued));

    $unlabelled = new StreamableAgentResponse('invocation', function () use ($leaseIsHeld): iterable {
        expect($leaseIsHeld())->toBeTrue();
        yield new TextDelta('event', 'message', 'Unlabelled', 1);
    }, new Meta);
    iterator_to_array(app(ConversationTurnService::class)->wrapStream($this->owner, $id, 60, $unlabelled));
    expect($leaseIsHeld())->toBeFalse();
});

it('does not lend the binding of a running wrapped stream to an unwrapped resume', function (): void {
    $id = ($this->pause)(new RememberingApprovalAgent);
    $outer = new StreamableAgentResponse('invocation', function (): iterable {
        yield new TextDelta('event', 'message', 'First', 1);
        yield new TextDelta('event', 'message', 'Second', 2);
    }, new Meta);
    $stream = app(ConversationTurnService::class)->wrapStream($this->owner, null, 60, $outer);

    foreach ($stream as $event) {
        $nested = (new RememberingApprovalAgent)->continue($id, as: $this->owner)->stream(Decisions::from(['call-1' => true]));
        expect(fn () => iterator_to_array($nested))->toThrow(AuthorizationException::class, 'Wrap a streamed tool approval');
    }

    expect(CountingApprovalTool::$runs)->toBe(0);
});

it('does not lend a wrapped stream binding to another invocation that starts before its first event', function (): void {
    $allowed = ($this->pause)(new RememberingApprovalAgent);
    $other = ($this->pause)(new RememberingApprovalAgent);
    $outer = new StreamableAgentResponse('outer-invocation', fn (): array => [new TextDelta('event', 'message', 'Outer', 1)], new Meta);
    $outer->withinConversation($allowed, $this->owner);
    $stream = app(ConversationTurnService::class)->wrapStream($this->owner, $allowed, 60, $outer, function () use ($other): void {
        iterator_to_array((new RememberingApprovalAgent)->continue($other, as: $this->owner)->stream(Decisions::from(['call-1' => true])));
    });

    expect(fn () => iterator_to_array($stream))->toThrow(AuthorizationException::class, 'Wrap a streamed tool approval');
    expect(CountingApprovalTool::$runs)->toBe(0);
});

it('refuses a resume whose approval target is missing or has vanished', function (): void {
    $agent = new RememberingApprovalAgent;
    $id = ($this->pause)($agent);
    $stream = $agent->continue($id, as: $this->owner)->stream(Decisions::from(['call-1' => true]));
    app(ConversationLifecycleService::class)->deleteSelected($this->owner, [$id]);

    expect(fn () => iterator_to_array(app(ConversationTurnService::class)->wrapStream($this->owner, null, 60, $stream)))
        ->toThrow(AuthorizationException::class, 'The assistant conversation is unavailable.')
        ->and(fn () => $agent->continue($id, as: $this->owner)->prompt(Decisions::from(['call-1' => true])))
        ->toThrow(AuthorizationException::class, 'The assistant conversation is unavailable.')
        ->and(fn () => (new RememberingApprovalAgent)->forUser($this->owner)->prompt(Decisions::from(['call-1' => true])))
        ->toThrow(AuthorizationException::class, 'The assistant conversation is unavailable.');
    expect(CountingApprovalTool::$runs)->toBe(0);
});

it('binds a wrapped stream only until the SDK has started it', function (): void {
    $id = ($this->pause)(new RememberingApprovalAgent);
    $bindings = app(ConversationStreamBindingService::class);
    $raw = new StreamableAgentResponse('bound-invocation', function () use ($bindings, $id): iterable {
        expect($bindings->isBound('bound-invocation'))->toBeTrue()
            ->and($bindings->conversationId('bound-invocation'))->toBe($id);
        yield new TextDelta('event', 'message', 'First', 1);
        yield new TextDelta('event', 'message', 'Second', 2);
    }, new Meta);
    $raw->withinConversation($id, $this->owner);

    foreach (app(ConversationTurnService::class)->wrapStream($this->owner, $id, 60, $raw) as $event) {
        expect($bindings->isBound('bound-invocation'))->toBeFalse();
    }

    expect($bindings->isBound('bound-invocation'))->toBeFalse();

    $failing = new StreamableAgentResponse('failing-invocation', function (): iterable {
        yield from [];

        throw new RuntimeException('Provider failed.');
    }, new Meta);
    $failing->withinConversation($id, $this->owner);
    expect(fn () => iterator_to_array(app(ConversationTurnService::class)->wrapStream($this->owner, $id, 60, $failing)))->toThrow(RuntimeException::class, 'Provider failed.')
        ->and($bindings->isBound('failing-invocation'))->toBeFalse();
});
