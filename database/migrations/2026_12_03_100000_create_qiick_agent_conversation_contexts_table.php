<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Migrations\AiMigration;
use Qiick\AiConversations\Models\ConversationContext;

return new class extends AiMigration
{
    public function up(): void
    {
        $schema = Schema::connection($this->getConnection() ?? DB::getDefaultConnection());
        $conversationsTable = config()->string('ai.conversations.tables.conversations', 'agent_conversations');
        $organisationsTable = config('ai-conversations.organisations_table');

        $schema->create(ConversationContext::TABLE, function (Blueprint $table) use ($conversationsTable, $organisationsTable): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('conversation_id', 36)->unique();
            $table->foreign('conversation_id')->references('id')->on($conversationsTable)->cascadeOnDelete();

            if (is_string($organisationsTable)) {
                $table->foreignUuid('organisation_id')->index()->constrained($organisationsTable)->restrictOnDelete();
            } else {
                $table->uuid('organisation_id')->index();
            }

            $table->json('metadata');
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection() ?? DB::getDefaultConnection())
            ->dropIfExists(ConversationContext::TABLE);
    }
};
