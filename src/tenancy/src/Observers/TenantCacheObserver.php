<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Observers;

use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenantRepository;

class TenantCacheObserver
{
    /**
     * Create the tenant cache observer.
     */
    public function __construct(
        protected TenantRepository $repository,
    ) {
    }

    /**
     * Forget committed tenant snapshots and physical binding mappings.
     */
    public function saved(Tenant $tenant): void
    {
        $keys = $this->repository->cacheKeysFor($tenant, changedBindingsOnly: true);
        $tenant->getConnection()->afterCommit(
            fn () => $this->repository->forgetMany($keys),
        );
    }
}
