<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Concerns;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphMany;
use Hypervel\Notifications\Notifiable;
use Hypervel\Tenancy\Models\TenantNotification;

/**
 * @phpstan-require-extends Model
 */
trait TenantNotifiable
{
    use Notifiable;

    /**
     * Get the entity's tenant-owned notifications.
     */
    public function notifications(): MorphMany
    {
        return $this->morphMany(TenantNotification::class, 'notifiable')
            ->latest();
    }
}
