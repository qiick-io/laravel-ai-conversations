<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\AiConversations\Erasure\AiConversationsEraser;
use Qiick\Standards\Erasure\Support\ErasureFixture;
use Qiick\Standards\Erasure\Support\ErasurePerson;

/** The SDK owns the two history tables. The package uses no persistent per-person cache or files. */
return new class implements ErasureFixture
{
    public function packageName(): string
    {
        return 'qiick/laravel-ai-conversations';
    }

    public function eraserClass(): string
    {
        return AiConversationsEraser::class;
    }

    public function connectionName(): ?string
    {
        return null;
    }

    public function tables(): array
    {
        return [
            'agent_conversations' => [
                'id' => 'personal', 'participant_type' => 'other', 'participant_id' => 'personal',
                'title' => 'personal', 'created_at' => 'other', 'updated_at' => 'other',
            ],
            'agent_conversation_messages' => [
                'id' => 'personal', 'conversation_id' => 'personal', 'participant_type' => 'other', 'participant_id' => 'personal',
                'agent' => 'other', 'role' => 'other', 'status' => 'other', 'content' => 'personal',
                'attachments' => 'personal', 'steps' => 'personal', 'usage' => 'personal', 'meta' => 'personal',
                'created_at' => 'other', 'updated_at' => 'other',
            ],
            'agent_conversation_contexts' => [
                'id' => 'other', 'public_id' => 'personal', 'conversation_id' => 'personal', 'organisation_id' => 'other',
                'metadata' => 'personal', 'schema_version' => 'other', 'created_at' => 'other', 'updated_at' => 'other',
            ],
        ];
    }

    public function retainedCleartextColumns(): array
    {
        return [];
    }

    public function diskPaths(ErasurePerson $person): array
    {
        return [];
    }

    public function additionalConnections(): array
    {
        return [];
    }

    public function makePerson(): ErasurePerson
    {
        return ErasurePerson::fresh((string) random_int(10_000_000, 99_999_999));
    }

    public function seed(ErasurePerson $person, ?string $organisationId): void
    {
        $conversationId = (string) Str::uuid7();
        $now = now()->utc();
        $personalJson = json_encode($person->searchableValues(), JSON_THROW_ON_ERROR);
        DB::table('agent_conversations')->insert([
            'id' => $conversationId,
            'participant_type' => User::class,
            'participant_id' => $person->userId,
            'title' => 'Title '.$person->userPublicId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('agent_conversation_contexts')->insert([
            'conversation_id' => $conversationId,
            'public_id' => (string) Str::uuid7(),
            'organisation_id' => $organisationId ?? (string) Str::uuid(),
            'metadata' => $personalJson,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('agent_conversation_messages')->insert([
            'id' => (string) Str::uuid7(),
            'conversation_id' => $conversationId,
            'participant_type' => User::class,
            'participant_id' => $person->userId,
            'agent' => 'Assistant',
            'role' => 'user',
            'status' => 'completed',
            'content' => 'Message '.$person->userPublicId,
            'attachments' => $personalJson,
            'steps' => $personalJson,
            'usage' => $personalJson,
            'meta' => $personalJson,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function supportsOrganisationScope(): bool
    {
        return true;
    }

    public function organisationScopedTables(): array
    {
        return array_keys($this->tables());
    }

    public function cacheKeys(ErasurePerson $person): array
    {
        return [];
    }

    public function call(Closure $erase): object
    {
        return $erase();
    }
};
