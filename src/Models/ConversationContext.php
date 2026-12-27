<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;

/**
 * @api Organisation boundary and public identity for an SDK conversation.
 *
 * @property string $public_id
 * @property string $conversation_id
 * @property string $organisation_id
 * @property int $schema_version
 * @property array<string, mixed>|null $metadata
 */
final class ConversationContext extends Model
{
    public const string TABLE = 'agent_conversation_contexts';

    public const string ORGANISATION_INDEX = 'agent_conversation_contexts_organisation_conversation_index';

    // PCOV cannot attribute constant declarations to the migration and storage tests that assert this version.
    public const int SCHEMA_VERSION = 1; // @pest-mutate-ignore:IncrementInteger,DecrementInteger

    protected $table = self::TABLE;

    public function getConnectionName(): ?string
    {
        $connection = config('ai.conversations.connection');

        return is_string($connection) ? $connection : null;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['metadata' => 'array', 'schema_version' => 'integer'];
    }

    /** Eloquent calls this for both hydrated dates and values being written. */
    protected function asDateTime($value)
    {
        if (is_string($value) && ! is_numeric($value)) {
            return Date::parse($value, 'UTC')->utc();
        }

        return parent::asDateTime($value)->avoidMutation()->utc();
    }
}
