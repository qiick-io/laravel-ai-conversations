<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Services\ConversationConfigurationService;
use Qiick\AiConversations\Services\ConversationLifecycleService;
use RuntimeException;
use Throwable;

/** @internal */
final class CheckConversationsCommand extends Command
{
    protected $signature = 'ai-conversations:check';

    protected $description = 'Validate AI Conversations configuration, writer schema and turn locks';

    // PCOV cannot attribute constant declarations to the lock probe tests.
    private const int PROBE_LEASE_SECONDS = 10; // @pest-mutate-ignore:IncrementInteger,DecrementInteger

    public function handle(ConversationLifecycleService $lifecycle, ConversationConfigurationService $configuration): int
    {
        $errors = $configuration->errors();

        try {
            $schemaErrors = $this->schemaErrors($lifecycle->connection()->getSchemaBuilder(), $configuration);
            $errors = [...$errors, ...$schemaErrors];

            if ($schemaErrors !== []) {
                $errors[] = 'Apply the required migrations. For a disposable beta database, see UPGRADING.md#upgrading-from-a-beta.';
            }
        } catch (Throwable) {
            $errors[] = 'Could not inspect the AI conversation writer schema. Verify the SDK database connection.';
        }

        try {
            $this->checkLock($configuration);
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        } catch (Throwable) {
            $errors[] = 'ai-conversations.lock.store could not acquire and release an exclusive lock.';
        }

        foreach (array_unique($errors) as $error) {
            $this->error($error);
        }

        if ($errors !== []) {
            return self::FAILURE;
        }

        $this->info('AI conversation configuration, schema and turn locks are valid.');

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function schemaErrors(Builder $schema, ConversationConfigurationService $configuration): array
    {
        $conversations = (new Conversation)->getTable();
        $messages = (new ConversationMessage)->getTable();
        $contexts = ConversationContext::TABLE;
        $tables = [
            $conversations => [['id', 'title'], ['participant_type', 'participant_id', 'created_at', 'updated_at']],
            $messages => [['id', 'conversation_id', 'agent', 'role', 'content', 'attachments', 'steps', 'usage', 'meta', 'status'],
                ['participant_type', 'participant_id', 'created_at', 'updated_at']],
            $contexts => [['id', 'public_id', 'conversation_id', 'organisation_id', 'metadata', 'schema_version', 'created_at', 'updated_at'], []],
        ];
        $errors = [];

        foreach ($tables as $table => [$required, $nullable]) {
            if (! $schema->hasTable($table)) {
                $errors[] = 'Missing AI conversation table: '.$table;

                continue;
            }

            $columns = array_column($schema->getColumns($table), 'nullable', 'name');

            foreach ([...$required, ...$nullable] as $column) {
                if (! array_key_exists($column, $columns)) {
                    $errors[] = sprintf('Missing AI conversation column: %s.%s', $table, $column);
                } elseif ($columns[$column] && in_array($column, $required, true)) {
                    $errors[] = sprintf('AI conversation column must be non-nullable: %s.%s', $table, $column);
                }
            }

            if (! $schema->hasIndex($table, ['id'], 'primary')) {
                $errors[] = sprintf('Missing AI conversation primary key: %s.id', $table);
            }
        }

        if (! $schema->hasTable($contexts)) {
            return $errors;
        }

        foreach (['public_id', 'conversation_id'] as $column) {
            if (! $schema->hasIndex($contexts, [$column], 'unique')) {
                $errors[] = 'Missing AI conversation unique index: '.$contexts.'.'.$column;
            }
        }

        if (! $schema->hasIndex($contexts, ['organisation_id', 'conversation_id'])) {
            $errors[] = 'Missing AI conversation index: '.$contexts.' (organisation_id, conversation_id)';
        }

        try {
            $organisations = $configuration->organisationsTable();
        } catch (InvalidArgumentException) {
            $organisations = null;
        }

        $foreignKeys = collect($schema->getForeignKeys($contexts));
        $requiredKeys = ['conversation_id' => [$conversations, 'cascade']];

        if ($organisations !== null) {
            $requiredKeys['organisation_id'] = [$organisations, 'restrict'];
        }

        foreach ($requiredKeys as $column => [$table, $onDelete]) {
            [$targetSchema, $targetTable] = $schema->parseSchemaAndTable($table);
            $targetTable = $schema->getConnection()->getTablePrefix().$targetTable;
            $foreignKey = $foreignKeys->first(static function (array $key) use ($column, $targetSchema, $targetTable, $onDelete): bool {
                $expected = [[$column], $targetSchema ?? $key['foreign_schema'], $targetTable, ['id'], $onDelete];

                return [$key['columns'], $key['foreign_schema'], $key['foreign_table'], $key['foreign_columns'], $key['on_delete']] === $expected;
            });

            if ($foreignKey === null) {
                $errors[] = sprintf('Incorrect AI conversation foreign key: %s.%s must reference %s.id with ON DELETE %s.', $contexts, $column, $table, strtoupper($onDelete));
            }
        }

        return $errors;
    }

    private function checkLock(ConversationConfigurationService $configuration): void
    {
        $store = $configuration->lockStore();
        $key = sprintf('ai-conversations:v1:check:%s', Str::uuid7());
        $lock = $store->lock($key, self::PROBE_LEASE_SECONDS);

        if (! $lock->get()) {
            throw new RuntimeException('Could not acquire the deploy probe lock.');
        }

        try {
            $contender = $store->lock($key, self::PROBE_LEASE_SECONDS);

            if ($contender->get()) {
                $contender->release();

                throw new RuntimeException('The deploy probe lock was not exclusive.');
            }
        } finally {
            if (! $lock->release()) {
                throw new RuntimeException('Could not release the deploy probe lock.');
            }
        }
    }
}
