<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Contracts;

use Hypervel\Database\Eloquent\Relations\MorphTo;

interface Activity
{
    /**
     * Get the subject of the activity.
     */
    public function subject(): MorphTo;

    /**
     * Get the causer of the activity.
     */
    public function causer(): MorphTo;

    /**
     * Get an activity property.
     */
    public function getProperty(string $propertyName, mixed $defaultValue = null): mixed;
}
