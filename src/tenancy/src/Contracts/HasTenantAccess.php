<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

interface HasTenantAccess
{
    /**
     * Determine whether the subject belongs to the tenant.
     */
    public function belongsToTenant(Tenant|string $tenant): bool;
}
