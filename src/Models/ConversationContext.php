<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Models;

use Illuminate\Database\Eloquent\Model;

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
}
