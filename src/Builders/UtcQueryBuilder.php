<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Builders;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;

/** @internal Normalizes the SDK's date bindings without changing the application clock. */
final class UtcQueryBuilder extends Builder
{
    public function castBinding($value): mixed
    {
        return $value instanceof DateTimeInterface ? CarbonImmutable::instance($value)->utc() : parent::castBinding($value);
    }
}
