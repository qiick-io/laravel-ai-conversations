<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Events;

use Qiick\AiConversations\Erasure\ErasureReport;

/** @api Reports a committed conversation erasure without identifying the person. */
final readonly class SubjectErasedEvent
{
    public function __construct(public ErasureReport $report) {}
}
