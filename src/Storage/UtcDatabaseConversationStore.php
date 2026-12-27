<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Storage;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Storage\DatabaseConversationStore;
use Qiick\AiConversations\Builders\UtcQueryBuilder;

/** @internal Keeps the stock SDK persistence and ensures its timezone-free dates represent UTC. */
final class UtcDatabaseConversationStore extends DatabaseConversationStore
{
    protected function table(string $table): Builder
    {
        return (new UtcQueryBuilder(DB::connection($this->connection)))->from($table)->useWritePdo()
            ->afterQuery(static function (Collection $rows): void {
                foreach ($rows as $row) {
                    // The SDK feeds the raw creation date to its transcript date parser.
                    if (is_object($row) && is_string($row->created_at ?? null) && filled($row->created_at)) {
                        $row->created_at = Carbon::parse($row->created_at, 'UTC');
                    }
                }
            });
    }
}
