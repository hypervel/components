<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Fixtures\Grpc;

use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant;

use function is_string;

readonly class TenancyGrpcSubject implements HasTenantAccess
{
    public function __construct(
        public string $tenantKey,
        public bool $hasAccess,
    ) {
    }

    /**
     * Determine whether the fixture subject may enter the tenant.
     */
    public function belongsToTenant(Tenant|string $tenant): bool
    {
        $tenantKey = is_string($tenant)
            ? $tenant
            : $tenant->getTenantKey();

        return $this->hasAccess && $this->tenantKey === $tenantKey;
    }
}
