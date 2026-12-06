<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Models;

use Hypervel\ActivityLog\Models\Concerns\LogsActivity;
use Hypervel\ActivityLog\Support\LogOptions;

class ArticleWithLogDescriptionClosure extends Article
{
    use LogsActivity;

    /**
     * Get the activity log options.
     */
    public function getActivityLogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->setDescriptionForEvent(
                static fn (string $eventName): string => $eventName,
            );
    }
}
