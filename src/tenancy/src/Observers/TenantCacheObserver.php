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

    public function created(Tenant $tenant): void
    {
        $this->forgetAfterCommit($tenant, changedBindingsOnly: false);
    }

    public function updated(Tenant $tenant): void
    {
        $this->forgetAfterCommit($tenant, changedBindingsOnly: true);
    }

    private function forgetAfterCommit(Tenant $tenant, bool $changedBindingsOnly): void
    {
        $keys = $this->repository->cacheKeysFor($tenant, $changedBindingsOnly);
        $tenant->getConnection()->afterCommit(
            fn () => $this->repository->forgetMany($keys),
        );
    }
}
