<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Migrations\AiMigration;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Services\ConversationConfigurationService;

return new class extends AiMigration
{
    public function up(): void
    {
        $schema = Schema::connection($this->getConnection() ?? DB::getDefaultConnection());
        $conversationsTable = config()->string('ai.conversations.tables.conversations', 'agent_conversations');
        $organisationsTable = app(ConversationConfigurationService::class)->organisationsTable();

        $schema->create(ConversationContext::TABLE, function (Blueprint $table) use ($conversationsTable, $organisationsTable): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('conversation_id', 36)->unique();
            $table->foreign('conversation_id')->references('id')->on($conversationsTable)->cascadeOnDelete();

            if ($organisationsTable !== null) {
                $table->foreignUuid('organisation_id')->constrained($organisationsTable)->restrictOnDelete();
            } else {
                $table->uuid('organisation_id');
            }

            $table->index(['organisation_id', 'conversation_id'], ConversationContext::ORGANISATION_INDEX);
            $table->json('metadata');
            // Frozen at the first format version: a later ConversationContext::SCHEMA_VERSION must not change this released migration.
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
