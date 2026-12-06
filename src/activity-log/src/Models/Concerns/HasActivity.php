<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Models\Concerns;

use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphMany;

/**
 * @phpstan-require-extends Model
 */
trait HasActivity
{
    use CausesActivity;
    use LogsActivity;

    /**
     * Get activities involving this model.
     *
     * @return MorphMany<ActivityContract&Model, $this>
     */
    public function activities(): MorphMany
    {
        return $this->activitiesAsSubject();
    }
}
