<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;
use Laravel\Ai\Models\Conversation;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\AiConversations\Data\ConversationActorData;
use Qiick\AiConversations\Models\ConversationContext;

/** @api Applies one live owner-and-organisation check to lists, IDs and SDK interactions. */
final readonly class ConversationAccessService
{
    public function __construct(private Container $container) {}

    public function actor(): ?ConversationActorData
    {
        $actor = $this->policy()->actor();

        return $actor !== null && self::isConversationId($actor->organisationId) ? $actor : null;
    }

    public static function isConversationId(string $id): bool
    {
        return strlen($id) === 36 && strtolower($id) === $id && Str::isUuid($id);
    }

    /** @return Builder<Conversation> */
    public function visibleTo(object $participant): Builder
    {
        $actor = $this->actor();

        return $actor !== null && $actor->matches(Conversation::participantType($participant), Conversation::participantKey($participant))
            ? $this->forActor($actor)
            : Conversation::query()->whereRaw('1 = 0');
    }

    /** Resolves a public ID or a legacy SDK ID through the same perimeter. */
    public function find(object $participant, string $id): ?Conversation
    {
        if (! self::isConversationId($id)) {
            return null;
        }

        $visible = $this->visibleTo($participant);

        return (clone $visible)->whereIn('id', ConversationContext::query()->select('conversation_id')->where('public_id', $id))->first()
            ?? $visible->whereKey($id)->first();
    }

    public function authorizeActor(): ConversationActorData
    {
        return $this->actor() ?? throw new AuthorizationException('The assistant conversation is unavailable.');
    }

    /** @internal The SDK uses its own ID for storage, even when the caller uses a public ID. */
    public function authorizeStored(ConversationActorData $actor, string $id, bool $isWrite = false): Conversation
    {
        if (! self::isConversationId($id)) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }

        $conversations = $this->forActor($actor)->whereKey($id);

        if ($isWrite) {
            $this->policy()->lockActor($actor);
            $conversations->lockForUpdate();
        }

        return $conversations->first() ?? throw new AuthorizationException('The assistant conversation is unavailable.');
    }

    /**
     * @internal
     *
     * @return Builder<Conversation>
     */
    public function forActor(ConversationActorData $actor): Builder
    {
        return $this->ownedBy($actor->participantType, $actor->participantId)
            ->whereIn('id', $this->organisationConversationIds($actor->organisationId));
    }

    /**
     * @internal
     *
     * @return Builder<Conversation>
     */
    public function ownedBy(string $participantType, string|int $participantId): Builder
    {
        return Conversation::query()->useWritePdo()
            ->where('participant_type', $participantType)->where('participant_id', $participantId);
    }

    /** @internal */
    public function organisationConversationIds(string $organisationId): QueryBuilder
    {
        return ConversationContext::query()->toBase()->select('conversation_id')->where('organisation_id', $organisationId);
    }

    /** @internal */
    public function policy(): ConversationPolicyContract
    {
        return $this->container->make(ConversationPolicyContract::class);
    }
}
