<?php

declare(strict_types=1);

namespace Hypervel\Head\Integrations\Tenancy;

use Hypervel\Head\Tags\Canonical;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\Urls\TenantOriginGenerator;

class TenancyIntegration
{
    /**
     * Create the Head tenancy integration.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected TenantRepository $tenants,
        protected SurfaceMatcher $surfaces,
        protected TenantOriginGenerator $origins,
    ) {
    }

    /**
     * Register the fallback canonical origin resolver for tenant requests.
     */
    #[BootOnly]
    public function boot(): void
    {
        Canonical::resolveDefaultOriginUsing($this->resolveCanonicalOrigin(...));
    }

    /**
     * Resolve the canonical origin for the current domain-based tenant request.
     */
    public function resolveCanonicalOrigin(): ?string
    {
        $resolution = $this->tenancy->resolution();

        if ($resolution === null) {
            return null;
        }

        $hostname = $resolution->domain !== null && ! $resolution->domain->isPrimary
            ? $this->tenants->primaryHostname(
                $resolution->tenant->getTenantKey(),
                $resolution->role->name,
            )
            : $this->surfaces->servingHostname($resolution);

        return $hostname === null
            ? null
            : $this->origins->generate($hostname, $resolution->role);
    }
}
