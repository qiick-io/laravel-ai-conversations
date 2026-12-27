<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Policies;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\Access\Principals\Principal;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\AiConversations\Data\ConversationActorData;
use Qiick\AiConversations\Enums\ConversationOperationEnum;
use Qiick\AiConversations\Models\ConversationContext;

/** @api Resolves web owners from laravel-access when its host has verified the team perimeter. */
final readonly class AccessConversationPolicy implements ConversationPolicyContract
{
    public function __construct(private Container $container) {}

    public function actor(): ?ConversationActorData
    {
        $member = $this->member();
        $actor = $this->currentActor($member);

        if ($member === null || $actor === null) {
            return null;
        }

        $account = $member->newQuery()->useWritePdo()->whereKey($actor->participantId)->first();

        return $this->isActiveAccount($account) && $this->membership($actor)->exists() ? $actor : null;
    }

    public function lockActor(ConversationActorData $actor, ConversationOperationEnum $operation, ?string $conversationPublicId = null): void
    {
        $member = $this->member();
        $current = $this->currentActor($member);
        $sdkConnection = (new ConversationContext)->getConnection();

        if ($member === null || $current === null || ! $current->matches($actor->participantType, $actor->participantId)
            || $current->organisationId !== $actor->organisationId || $member->getConnection() !== $sdkConnection
            || $sdkConnection->transactionLevel() === 0) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }

        $membership = $this->membership($actor);
        $account = $member->newQuery()->whereKey($actor->participantId)->lockForUpdate()->first();

        // Both deactivation paths must contend with these locks on the SDK connection.
        if (! $this->isActiveAccount($account) || $membership->getConnection() !== $sdkConnection
            || $membership->lockForUpdate()->first() === null) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }
    }

    private function isActiveAccount(?Model $account): bool
    {
        // A table without the column must not read as an active account, so the host notices at once.
        return $account !== null && array_key_exists('deactivated_at', $account->getRawOriginal())
            && $account->getRawOriginal('deactivated_at') === null;
    }

    private function currentActor(?Model $member): ?ConversationActorData
    {
        if ($member === null || ! $this->container->bound(TeamContextContract::class)) {
            return null;
        }

        $organisationId = $this->container->make(TeamContextContract::class)->currentId();

        return $organisationId === null ? null : ConversationActorData::forParticipant($member, $organisationId);
    }

    /** @return Builder<Principal> */
    private function membership(ConversationActorData $actor): Builder
    {
        $model = config('access.principals.model', Principal::class);

        if (! is_string($model) || ! is_a($model, Principal::class, true)) {
            throw new LogicException('access.principals.model must be an Access Principal model.');
        }

        return $model::query()->useWritePdo()->active()->where('type', 'user')
            ->where('organisation_id', $actor->organisationId)->where('user_id', $actor->participantId);
    }

    private function member(): ?Model
    {
        if (! $this->container->bound(AccessContext::class)) {
            return null;
        }

        $context = $this->container->make(AccessContext::class)->get();

        return $context?->kind === ActorKindEnum::WebSession && $context->user instanceof Model ? $context->user : null;
    }
}
