<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Http\Request;
use Hypervel\Tenancy\Contracts\TenantResolver;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenantRepository;

class DomainResolver implements TenantResolver
{
    /**
     * Create the domain tenant resolver.
     */
    public function __construct(
        protected DomainNormalizer $normalizer,
        protected SurfaceMatcher $surfaces,
        protected TenantRepository $repository,
    ) {
    }

    /**
     * Resolve the request hostname to a serving tenant domain.
     */
    public function resolve(Request $request): ResolverResult
    {
        try {
            $domain = $this->normalizer->normalize(
                $request->getHost(),
            );
        } catch (InvalidDomainException) {
            // A host without a registrable domain cannot be a tenant domain.
            return ResolverResult::notApplicable();
        }

        if ($this->surfaces->isLandlordRegistrableDomain(
            $domain->registrableDomain,
        )) {
            return ResolverResult::invalid();
        }

        $record = $this->repository->findByHostname($domain->hostname);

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
