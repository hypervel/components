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
     * Guard the grant's subject identity.
     */
    public function updating(TenantAccessGrant $grant): void
    {
        if ($grant->isDirty(['subject_type', 'subject_id'])) {
            throw TenantAccessGrantException::immutableSubject();
        }
    }

    /**
     * Invalidate the cached decision after the grant is committed.
     */
    public function saved(TenantAccessGrant $grant): void
    {
        $this->repository->forgetGrant($grant);
    }

    public function counterUpdated(TenantAccessGrant $grant): void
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
