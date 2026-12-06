<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;

final readonly class ResolutionOutcome
{
    /**
     * Create a completed tenant-resolution outcome.
     */
    public function __construct(
        public Tenant&Model $tenant,
        public string $resolver,
        public DomainRole $role,
        public ?DomainRecord $domain = null,
    ) {
        if ($domain !== null && $domain->tenantKey !== $tenant->getTenantKey()) {
            throw TenantMismatchException::forResolution(
                $tenant->getTenantKey(),
                $domain->tenantKey,
            );
        }
    }
}
