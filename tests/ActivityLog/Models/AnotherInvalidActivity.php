<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Models;

use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Support\Arr;

class AnotherInvalidActivity implements ActivityContract
{
    protected string $table = 'activity_log';

    public array $guarded = [];

    protected array $casts = [
        'properties' => 'collection',
    ];

    /**
     * Get the activity subject.
     */
    public function subject(): MorphTo
    {
        if (config()->boolean('activity-log.include_soft_deleted_subjects')) {
            return $this->morphTo()->withTrashed();
        }

        return $this->morphTo();
    }

    /**
     * Get the activity causer.
     */
    public function causer(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Get an activity property.
     */
    public function getProperty(string $propertyName, mixed $defaultValue = null): mixed
    {
        return Arr::get($this->properties->toArray(), $propertyName, $defaultValue);
    }
}
