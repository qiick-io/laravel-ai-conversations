<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Ai\Storage\DatabaseConversationStore;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\Standards\Conformance\Support\SchemaInspector;

require_once __DIR__.'/../Conformance/Support/SchemaInspector.php';

it('keeps the upstream migration and the package foreign key compatible on the active engine', function (): void {
    $catalog = new SchemaInspector;
    expect($catalog->foreignKeysWithoutIndex())->toBe([])
        ->and(Schema::hasColumns('agent_conversations', ['id', 'participant_type', 'participant_id', 'title', 'created_at', 'updated_at']))->toBeTrue()
        ->and(Schema::hasColumns('agent_conversation_messages', ['id', 'conversation_id', 'content', 'attachments', 'steps', 'usage', 'meta', 'status']))->toBeTrue()
        ->and(Schema::hasIndex(ConversationContext::TABLE, ['organisation_id', 'conversation_id']))->toBeTrue()
        ->and(Schema::hasIndex(ConversationContext::TABLE, ['public_id'], 'unique'))->toBeTrue()
        ->and(Schema::hasIndex(ConversationContext::TABLE, ['conversation_id'], 'unique'))->toBeTrue();

    $id = (new DatabaseConversationStore)->storeConversation('member', 100, 'Legacy');
    $record = [
        'conversation_id' => $id,
        'public_id' => (string) Str::uuid7(),
        'organisation_id' => (string) Str::uuid7(),
        'metadata' => '{}',
        'created_at' => now()->utc(),
        'updated_at' => now()->utc(),
    ];
    DB::table(ConversationContext::TABLE)->insert($record);
    expect(fn () => DB::table(ConversationContext::TABLE)->insert([...$record, 'public_id' => (string) Str::uuid7()]))->toThrow(QueryException::class);
    expect(fn () => DB::table(ConversationContext::TABLE)->insert([...$record, 'conversation_id' => (string) Str::uuid7(), 'public_id' => (string) Str::uuid7()]))->toThrow(QueryException::class);
    DB::table('agent_conversations')->where('id', $id)->delete();
    expect(DB::table(ConversationContext::TABLE)->count())->toBe(0);
});
