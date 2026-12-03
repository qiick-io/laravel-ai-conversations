<?php

declare(strict_types=1);

return [
    'migrations_load' => env('AI_CONVERSATIONS_MIGRATIONS_LOAD', true),
    'schedule_prune' => true,
    'retention_days' => env('AI_CONVERSATIONS_RETENTION_DAYS'),

    // Optional organisation table on the SDK connection. Set before the first migration.
    'organisations_table' => null,

    // The erasure orchestrator uses the same class or morph alias as the SDK.
    'participant_type' => 'App\Models\User',
];
