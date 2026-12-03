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
        $member = $this->member();

        if ($member === null || ! $this->container->bound(TeamContextContract::class)) {
            return null;
        }

        $organisationId = $this->container->make(TeamContextContract::class)->currentId();

        return is_string($organisationId) ? ConversationActorData::forParticipant($member, $organisationId) : null;
    }

    public function lockActor(ConversationActorData $actor): void
    {
        $member = $this->member();
        $sdkConnection = (new ConversationContext)->getConnection();

        if ($member === null || $member->getConnection() !== $sdkConnection
            || $member->newQuery()->whereKey($actor->participantId)->lockForUpdate()->first() === null
            || $this->actor() != $actor) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }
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
