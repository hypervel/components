<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Support;

class ActivityLogStatus
{
    protected bool $enabled;

    public function __construct(ActivityLogConfiguration $configuration)
    {
        $this->enabled = $configuration->enabled();
    }

    /**
     * Enable activity logging.
     */
    public function enable(): bool
    {
        return $this->enabled = true;
    }

    /**
     * Disable activity logging.
     */
    public function disable(): bool
    {
        return $this->enabled = false;
    }

    /**
     * Determine whether activity logging is disabled.
     */
    public function disabled(): bool
    {
        return ! $this->enabled;
    }
}
