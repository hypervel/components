<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Http\Request;
use Hypervel\Tenancy\Contracts\TenantResolver;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenantRepository;

use function rtrim;

class DomainResolver implements TenantResolver
{
    /**
     * Create the domain tenant resolver.
     */
    public function __construct(
        protected SurfaceMatcher $surfaces,
        protected TenantRepository $repository,
    ) {
    }

    /**
     * Resolve the request hostname to a serving tenant domain.
     */
    public function resolve(Request $request): ResolverResult
    {
        // The request host is lowercase and holds only hostname characters, and stored
        // domains are canonical, so no other spelling of a hostname can match one.
        $hostname = rtrim($request->getHost(), '.');

        if ($this->surfaces->isWithinLandlordBoundary($hostname)) {
            return ResolverResult::invalid();
        }

        $record = $this->repository->findByHostname($hostname, $request);

        if ($record === null) {
            return ResolverResult::notApplicable();
        }

        if (
            $record->tenantKey === Tenant::LANDLORD_KEY
            || $record->role === DomainRole::LANDLORD_NAME
        ) {
            return ResolverResult::invalid();
        }

        $tenant = $this->repository->findByKey($record->tenantKey);

        if ($tenant === null || ! $tenant->isActive()) {
            return ResolverResult::invalid();
        }

        return ResolverResult::resolved($tenant, $record);
    }
}
