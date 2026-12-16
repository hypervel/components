<?php

declare(strict_types=1);

namespace Hypervel\Fortify\Integrations\Tenancy;

use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Fortify\Fortify;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\TenancyManager;

class TenancyIntegration
{
    /**
     * Create the Fortify tenancy integration.
     */
    public function __construct(
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Wire tenant membership enforcement and two-factor challenge tenant scoping.
     *
     * Fortify's login restriction and tenant-key resolver callbacks persist for
     * the worker lifetime and apply to every subsequent authentication flow.
     */
    #[BootOnly]
    public function boot(): void
    {
        $tenancy = $this->tenancy;

        Fortify::restrictLoginUsing(
            static function (Authenticatable $user) use ($tenancy): bool {
                $tenant = $tenancy->tenant();

                if ($tenant === null) {
                    return true;
                }

                return $user instanceof HasTenantAccess && $user->belongsToTenant($tenant);
            },
        );

        Fortify::resolveCurrentTenantKeyUsing(
            static fn (): ?string => $tenancy->tenantKey(),
        );
    }
}
