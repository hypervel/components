<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Enums;

use function in_array;

enum TenantStatus: string
{
    case Provisioning = 'provisioning';
    case Active = 'active';
    case Suspended = 'suspended';
    case Maintenance = 'maintenance';
    case Archived = 'archived';

    /**
     * Determine whether the tenant can process background work.
     */
    public function processesBackgroundWork(): bool
    {
        return in_array($this, [self::Provisioning, self::Active, self::Maintenance], true);
    }
}
