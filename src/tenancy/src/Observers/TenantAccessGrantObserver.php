<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Observers;

use Hypervel\Tenancy\Exceptions\TenantAccessGrantException;
use Hypervel\Tenancy\Models\TenantAccessGrant;
use Hypervel\Tenancy\TenantAccessGrantRepository;

class TenantAccessGrantObserver
{
    /**
     * Create the access-grant observer.
     */
    public function __construct(protected TenantAccessGrantRepository $repository)
    {
    }

    /**
     * Guard the grant's tenant-subject identity.
     */
    public function updating(TenantAccessGrant $grant): void
    {
        if ($grant->isDirty([
            'tenant_id',
            'subject_type',
            'subject_id',
        ])) {
            throw TenantAccessGrantException::immutableIdentity();
        }
    }

    /**
     * Invalidate the cached decision after the grant is committed.
     */
    public function saved(TenantAccessGrant $grant): void
    {
        $this->repository->forgetGrant($grant);
    }

    /**
     * Invalidate grants removed by ordinary model writes or tenant purge.
     */
    public function deleted(TenantAccessGrant $grant): void
    {
        $this->repository->forgetGrant($grant);
    }
}
