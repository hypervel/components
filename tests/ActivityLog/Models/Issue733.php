<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Models;

use Hypervel\ActivityLog\Models\Concerns\LogsActivity;
use Hypervel\ActivityLog\Support\LogOptions;

class Issue733 extends Article
{
    use LogsActivity;

    protected static array $recordEvents = [
        'retrieved',
    ];

    /**
     * Get the options for logging activity.
     */
    public function getActivityLogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->dontLogEmptyChanges()
            ->logOnly(['name']);
    }
}
