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
use Qiick\AiConversations\Enums\ConversationOperationEnum;
use Qiick\AiConversations\Models\ConversationContext;

/** @api Applies one live owner-and-organisation check to lists, IDs and SDK interactions. */
final readonly class ConversationAccessService
{
    /** @internal Name of the owner-and-organisation scope on the builder that visibleTo() returns. */
    public const string PERIMETER_SCOPE = 'ai-conversations.perimeter';

    public function __construct(private Container $container) {}

    public function actor(): ?ConversationActorData
    {
        return $this->policy()->actor();
    }

    /** @internal */
    public static function isCanonicalUuid(string $id): bool
    {
        return Str::isUuid($id) && strtolower($id) === $id;
    }

    /** @return Builder<Conversation> */
    public function visibleTo(object $participant): Builder
    {
        $actor = $this->actor();
        $visibleActor = $actor !== null && $actor->matches(Conversation::participantType($participant), Conversation::participantKey($participant))
            ? $actor
            : null;

        // Eloquent groups the caller's own filters before it adds a scope, so a later orWhere() cannot widen the perimeter.
        return Conversation::query()->useWritePdo()->withGlobalScope(self::PERIMETER_SCOPE, function (Builder $query) use ($visibleActor): void {
            if ($visibleActor === null) {
                $query->whereRaw('1 = 0');

                return;
            }

            $query->where('participant_type', $visibleActor->participantType)->where('participant_id', $visibleActor->participantId)
                ->whereIn('id', $this->organisationConversationIds($visibleActor->organisationId));
        });
    }

    /** Resolves a public ID or a legacy SDK ID through the same perimeter. */
    public function find(object $participant, string $id): ?Conversation
    {
        if (! self::isCanonicalUuid($id)) {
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
    public function authorizeStored(ConversationActorData $actor, string $id, ?ConversationOperationEnum $operation = null): Conversation
    {
        if (! self::isCanonicalUuid($id)) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }

        $conversations = $this->forActor($actor)->whereKey($id);

        if ($operation !== null) {
            $publicId = ConversationContext::query()->useWritePdo()
                ->whereIn('conversation_id', (clone $conversations)->select('id'))->value('public_id');

            if (! is_string($publicId)) {
                throw new AuthorizationException('The assistant conversation is unavailable.');
            }

            $this->policy()->lockActor($actor, $operation, $publicId);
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
    public function organisationConversationIds(string $organisationId, bool $isInteractive = true): QueryBuilder
    {
        $contexts = ConversationContext::query()->toBase()->select('conversation_id')->where('organisation_id', $organisationId);

        return $isInteractive ? $contexts->where('schema_version', ConversationContext::SCHEMA_VERSION) : $contexts;
    }

    /** @internal */
    public function policy(): ConversationPolicyContract
    {
        return $this->container->make(ConversationPolicyContract::class);
    }
}
