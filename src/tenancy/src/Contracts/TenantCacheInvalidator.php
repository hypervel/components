<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

/**
 * @internal
 */
interface TenantCacheInvalidator
{
    public const string TAG = 'tenancy.cache_invalidators';

    /**
     * Invalidate cached state for a tenant after committed bulk data changes.
     */
    public function invalidateTenantCache(string $tenantKey): void;
}
