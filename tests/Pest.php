<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Qiick\AiConversations\Tests\Support\PackageTestCase;

pest()->extend(PackageTestCase::class)->use(DatabaseMigrations::class)->in('Feature', 'Erasure');
