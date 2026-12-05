<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

interface TenantDiskConfigResolver
{
    /**
     * Resolve the final disk configuration for the tenant.
     *
     * @param array<string, mixed> $baseConfig
     * @return array<string, mixed>
     */
    public function resolve(Tenant $tenant, array $baseConfig): array;
}
