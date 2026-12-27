<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Services;

use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/** @internal Validates host configuration consistently at boot and at the point of use. */
final class ConversationConfigurationService
{
    // PCOV cannot attribute constant declarations to the configuration and schedule tests.
    public const bool LOAD_MIGRATIONS = true; // @pest-mutate-ignore:TrueToFalse

    public const int RETENTION_DAYS = 365; // @pest-mutate-ignore:IncrementInteger,DecrementInteger

    public const bool SCHEDULE_RETENTION = true; // @pest-mutate-ignore:TrueToFalse

    public const string PARTICIPANT_TYPE = 'App\Models\User';

    /** @return list<string> */
    public function errors(): array
    {
        $errors = [];

        foreach ([$this->shouldLoadMigrations(...), $this->retentionDays(...), $this->shouldScheduleRetention(...),
            $this->organisationsTable(...), $this->participantType(...), $this->lockStoreName(...)] as $read) {
            try {
                $read();
            } catch (InvalidArgumentException $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        return $errors;
    }

    public function shouldLoadMigrations(): bool
    {
        return $this->boolean('migrations_load', self::LOAD_MIGRATIONS);
    }

    public function shouldScheduleRetention(): bool
    {
        return $this->boolean('retention.schedule', self::SCHEDULE_RETENTION);
    }

    public function retentionDays(): ?int
    {
        $retention = $this->section('retention');
        $value = array_key_exists('days', $retention) ? $retention['days'] : self::RETENTION_DAYS;

        if ($value === null) {
            return null;
        }

        if ((! is_int($value) && ! is_string($value))
            || ($days = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) === false) {
            throw new InvalidArgumentException('ai-conversations.retention.days must be a positive integer or null.');
        }

        return $days;
    }

    public function organisationsTable(): ?string
    {
        $table = config('ai-conversations.organisations_table');

        if ($table !== null && (! is_string($table) || ! preg_match('/\A[a-zA-Z_][a-zA-Z_0-9]*(?:\.[a-zA-Z_][a-zA-Z_0-9]*)?\z/', $table))) {
            throw new InvalidArgumentException('ai-conversations.organisations_table must be a table name or null.');
        }

        return $table;
    }

    /** Match the discriminator the SDK stores when Eloquent uses a morph map. */
    public function participantType(): string
    {
        $type = config('ai-conversations.participant_type', self::PARTICIPANT_TYPE);

        if (is_string($type)) {
            $class = Relation::getMorphedModel($type) ?? $type;

            if (class_exists($class)) {
                $alias = array_search($class, Relation::morphMap(), true);

                return $alias === false ? $class : (string) $alias;
            }
        }

        throw new InvalidArgumentException('ai-conversations.participant_type must resolve to an existing class or morph alias.');
    }

    public function lockStoreName(): ?string
    {
        $name = $this->section('lock')['store'] ?? null;

        if ($name !== null && (! is_string($name) || ! is_array(config('cache.stores.'.$name)))) {
            throw new InvalidArgumentException('ai-conversations.lock.store must name a configured cache store or be null.');
        }

        return $name;
    }

    /** Laravel cache drivers may implement storage without providing atomic locks. */
    public function lockStore(): LockProvider
    {
        $store = Cache::store($this->lockStoreName())->getStore();

        return $store instanceof LockProvider && ! $store instanceof NullStore ? $store
            : throw new InvalidArgumentException('ai-conversations.lock.store must support atomic locks.');
    }

    private function boolean(string $key, bool $default): bool
    {
        $value = config('ai-conversations.'.$key, $default);

        return is_bool($value) ? $value : throw new InvalidArgumentException(sprintf('ai-conversations.%s must be a boolean.', $key));
    }

    /** @return array<array-key, mixed> */
    private function section(string $key): array
    {
        $value = config('ai-conversations.'.$key, []);

        return is_array($value) ? $value : throw new InvalidArgumentException(sprintf('ai-conversations.%s must be an array.', $key));
    }
}
