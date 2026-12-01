<?php

declare(strict_types=1);

use Hypervel\ActivityLog\ActivityLogManager;
use Hypervel\ActivityLog\Support\ActivityLogger;

if (! function_exists('activity')) {
    /**
     * Create a fresh activity logger.
     */
    function activity(BackedEnum|string|null $logName = null): ActivityLogger
    {
        return app(ActivityLogManager::class)->logger($logName);
    }
}
