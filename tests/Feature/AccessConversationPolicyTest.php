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
use Qiick\AiConversations\Enums\ConversationOperationEnum;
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
        $table->dateTime('deactivated_at')->nullable();
    });
    Schema::create('principals', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->unsignedBigInteger('user_id');
        $table->string('type');
        $table->uuid('organisation_id');
        $table->dateTime('deactivated_at')->nullable();
        $table->dateTime('expires_at')->nullable();
    });

    try {
        $member = (new User)->setTable('conversation_test_accounts')->forceFill(['id' => 213]);
        DB::table('conversation_test_accounts')->insert(['id' => 213]);
        AccessContext::enter(new ActorContextData(ActorKindEnum::WebSession, $member));
        expect($policy->actor())->toBeNull();

        $teams->switchTo($organisationId);
        $actor = ConversationActorData::forParticipant($member, $organisationId);
        $principalId = (string) Str::uuid7();
        expect($policy->actor())->toBeNull();
        DB::table('principals')->insert([
            'id' => $principalId, 'user_id' => 213, 'type' => 'user', 'organisation_id' => $organisationId,
        ]);
        expect($policy->actor())->toEqual($actor);
        $lockActor = fn (ConversationActorData $candidate) => DB::transaction(fn () => $policy->lockActor($candidate, ConversationOperationEnum::Create));
        $lockActor($actor);
        expect(fn () => $policy->lockActor($actor, ConversationOperationEnum::Create))->toThrow(AuthorizationException::class)
            ->and(fn () => $lockActor(new ConversationActorData('different-morph', 213, $organisationId)))->toThrow(AuthorizationException::class)
            ->and(fn () => $lockActor(new ConversationActorData($actor->participantType, 214, $organisationId)))->toThrow(AuthorizationException::class)
            ->and(fn () => $lockActor(new ConversationActorData($actor->participantType, 213, (string) Str::uuid7())))->toThrow(AuthorizationException::class);

        $account = DB::table('conversation_test_accounts')->where('id', 213);
        $account->update(['deactivated_at' => now('UTC')]);
        expect($policy->actor())->toBeNull()->and(fn () => $lockActor($actor))->toThrow(AuthorizationException::class);
        $account->update(['deactivated_at' => null]);

        $principal = DB::table('principals')->where('id', $principalId);
        $principal->update(['deactivated_at' => now('UTC')]);
        expect($policy->actor())->toBeNull()
            ->and(fn () => $lockActor($actor))->toThrow(AuthorizationException::class);
        $principal->update(['deactivated_at' => null, 'expires_at' => now('UTC')->subSecond()]);
        expect(fn () => $lockActor($actor))->toThrow(AuthorizationException::class);
        $principal->update(['expires_at' => null]);

        $teams->switchTo(213);
        expect(fn () => $policy->actor())->toThrow(InvalidArgumentException::class, 'The organisation ID must be a lowercase UUID.');
        $teams->switchTo($organisationId);

        config(['database.connections.other_conversation_connection' => config('database.connections.'.config('database.default'))]);
        config(['ai.conversations.connection' => 'other_conversation_connection']);
        expect(fn () => $lockActor($actor))->toThrow(AuthorizationException::class);
        config(['ai.conversations.connection' => null]);

        AccessContext::clear();
        expect(fn () => $lockActor($actor))->toThrow(AuthorizationException::class);
        AccessContext::enter(new ActorContextData(ActorKindEnum::WebSession, null));
        expect($policy->actor())->toBeNull();
        AccessContext::enter(new ActorContextData(ActorKindEnum::WebSession, new GenericUser(['id' => 213])));
        expect($policy->actor())->toBeNull();
        AccessContext::enter(new ActorContextData(ActorKindEnum::ApiKey, $member));
        expect($policy->actor())->toBeNull();
        AccessContext::enter(new ActorContextData(ActorKindEnum::WebSession, $member));
        expect($policy->actor())->toEqual($actor);
        Schema::table('conversation_test_accounts', fn (Blueprint $table) => $table->dropColumn('deactivated_at'));
        expect($policy->actor())->toBeNull()->and(fn () => $lockActor($actor))->toThrow(AuthorizationException::class);
        DB::table('conversation_test_accounts')->where('id', 213)->delete();
        expect(fn () => $lockActor($actor))->toThrow(AuthorizationException::class);
    } finally {
        Schema::drop('principals');
        Schema::drop('conversation_test_accounts');
    }
});
