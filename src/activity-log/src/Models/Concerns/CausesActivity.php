<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Models\Concerns;

use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphMany;

/**
 * @phpstan-require-extends Model
 */
trait CausesActivity
{
    /**
     * Get activities caused by this model.
     *
     * @return MorphMany<ActivityContract&Model, $this>
     */
    public function activitiesAsCauser(): MorphMany
    {
        $activityModel = Container::getInstance()
            ->make(ActivityLogConfiguration::class)
            ->activityModel();

        return $this->morphMany(
            $activityModel,
            'causer',
        );
    }
}
