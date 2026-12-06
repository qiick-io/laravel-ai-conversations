<?php

declare(strict_types=1);

use Qiick\AiConversations\Services\ConversationConfigurationService;

return [
    'migrations_load' => env('AI_CONVERSATIONS_MIGRATIONS_LOAD', ConversationConfigurationService::LOAD_MIGRATIONS),
    'retention' => [
        'schedule' => ConversationConfigurationService::SCHEDULE_RETENTION,
        'days' => env('AI_CONVERSATIONS_RETENTION_DAYS', ConversationConfigurationService::RETENTION_DAYS),
    ],
    'lock' => ['store' => null],

    // Optional organisation table on the SDK connection. Set before the first migration.
    'organisations_table' => null,

    // The erasure orchestrator uses the same class or morph alias as the SDK.
    'participant_type' => ConversationConfigurationService::PARTICIPANT_TYPE,
];
