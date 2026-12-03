<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Policies;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\AiConversations\Data\ConversationActorData;
use Qiick\AiConversations\Models\ConversationContext;

/** @api Resolves web owners from laravel-access when its host has verified the team perimeter. */
final readonly class AccessConversationPolicy implements ConversationPolicyContract
{
    public function __construct(private Container $container) {}

    public function actor(): ?ConversationActorData
    {
        if (! $this->container->bound(AccessContext::class) || ! $this->container->bound(TeamContextContract::class)) {
            return null;
        }

        $context = $this->container->make(AccessContext::class)->get();
        $organisationId = $this->container->make(TeamContextContract::class)->currentId();

        return $context?->kind === ActorKindEnum::WebSession && $context->user instanceof Model && is_string($organisationId)
            ? ConversationActorData::forParticipant($context->user, $organisationId)
            : null;
    }

    public function lockActor(ConversationActorData $actor): void
    {
        $current = $this->actor();

        if ($current === null || ! $current->matches($actor->participantType, $actor->participantId) || $current->organisationId !== $actor->organisationId) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }

        $member = $this->container->make(AccessContext::class)->get()?->user;
        $sdkConnection = (new ConversationContext)->getConnection();

        if (! $member instanceof Model || $member->getConnection() !== $sdkConnection
            || $member->newQuery()->whereKey($actor->participantId)->lockForUpdate()->first() === null) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }
    }
}
