<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\AiConversations\Data\ConversationActorData;
use Qiick\AiConversations\Policies\AccessConversationPolicy;

it('uses the verified web actor and active Access team and locks the live account', function (): void {
    $isAccessRegistered = false;
    app()->beforeResolving(AccessContext::class, function () use (&$isAccessRegistered): void {
        expect($isAccessRegistered)->toBeTrue();
    });
    $policy = app(ConversationPolicyContract::class);
    expect($policy)->toBeInstanceOf(AccessConversationPolicy::class)
        ->and($policy->actor())->toBeNull();

    $isAccessRegistered = true;
    app()->instance(AccessContext::class, new AccessContext);
    expect($policy->actor())->toBeNull();

    $organisationId = (string) Str::uuid7();
    $teams = new class implements TeamContextContract
    {
        private string|int|null $id = null;

        public function currentId(): string|int|null
        {
            return $this->id;
        }

        public function switchTo(string|int|null $id): void
        {
            $this->id = $id;
        }
    };
    app()->instance(TeamContextContract::class, $teams);
    expect($policy->actor())->toBeNull();

    Schema::create('conversation_test_accounts', function (Blueprint $table): void {
        $table->id();
    });

    try {
        $member = (new User)->setTable('conversation_test_accounts')->forceFill(['id' => 213]);
        DB::table('conversation_test_accounts')->insert(['id' => 213]);
        AccessContext::enter(new ActorContextData(ActorKindEnum::WebSession, $member));
        expect($policy->actor())->toBeNull();

        $teams->switchTo($organisationId);
        $actor = ConversationActorData::forParticipant($member, $organisationId);
        expect($policy->actor())->toEqual($actor);
        DB::transaction(fn () => $policy->lockActor($actor));
        expect(fn () => $policy->lockActor(new ConversationActorData('different-morph', 213, $organisationId)))->toThrow(AuthorizationException::class)
            ->and(fn () => $policy->lockActor(new ConversationActorData($actor->participantType, 214, $organisationId)))->toThrow(AuthorizationException::class)
            ->and(fn () => $policy->lockActor(new ConversationActorData($actor->participantType, 213, (string) Str::uuid7())))->toThrow(AuthorizationException::class);

        config(['database.connections.other_conversation_connection' => config('database.connections.'.config('database.default'))]);
        config(['ai.conversations.connection' => 'other_conversation_connection']);
        expect(fn () => $policy->lockActor($actor))->toThrow(AuthorizationException::class);
        config(['ai.conversations.connection' => null]);

        AccessContext::clear();
        expect(fn () => $policy->lockActor($actor))->toThrow(AuthorizationException::class);
        AccessContext::enter(new ActorContextData(ActorKindEnum::WebSession, null));
        expect($policy->actor())->toBeNull();
        AccessContext::enter(new ActorContextData(ActorKindEnum::WebSession, new GenericUser(['id' => 213])));
        expect($policy->actor())->toBeNull();
        AccessContext::enter(new ActorContextData(ActorKindEnum::ApiKey, $member));
        expect($policy->actor())->toBeNull();
        AccessContext::enter(new ActorContextData(ActorKindEnum::WebSession, $member));
        DB::table('conversation_test_accounts')->where('id', 213)->delete();
        expect(fn () => $policy->lockActor($actor))->toThrow(AuthorizationException::class);
    } finally {
        Schema::drop('conversation_test_accounts');
    }
});
