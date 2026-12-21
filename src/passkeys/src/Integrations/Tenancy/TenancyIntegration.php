<?php

declare(strict_types=1);

namespace Hypervel\Passkeys\Integrations\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Request;
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Passkeys\Passkey;
use Hypervel\Passkeys\Passkeys;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\Urls\TenantOriginGenerator;

class TenancyIntegration
{
    /**
     * Create the Passkeys tenancy integration.
     */
    public function __construct(
        protected Application $app,
        protected TenancyManager $tenancy,
        protected SurfaceMatcher $surfaces,
        protected TenantOriginGenerator $origins,
        protected TenantTablePolicyRegistrar $tablePolicies,
    ) {
    }

    /**
     * Wire tenant-aware RP ID, allowed origins, login membership, purge cleanup, and global table policy.
     *
     * Passkey resolver and restriction callbacks persist for the worker lifetime
     * and apply whenever explicit application config or callbacks do not override them.
     */
    #[BootOnly]
    public function boot(): void
    {
        $tenancy = $this->tenancy;
        $surfaces = $this->surfaces;
        $origins = $this->origins;

        Passkeys::resolveDefaultRelyingPartyIdUsing(
            static function (Request $request) use ($tenancy, $surfaces): ?string {
                $resolution = $tenancy->resolution();

                return $resolution === null
                    ? null
                    : $surfaces->servingHostname($resolution);
            },
        );

        Passkeys::resolveDefaultAllowedOriginsUsing(
            static function (Request $request) use ($tenancy, $surfaces, $origins): ?array {
                $resolution = $tenancy->resolution();

                if ($resolution === null) {
                    return null;
                }

                $hostname = $surfaces->servingHostname($resolution);

                return $hostname !== null
                    ? [$origins->generate($hostname, $resolution->role)]
                    : null;
            },
        );

        Passkeys::restrictLoginUsing(
            static function (Request $request, PasskeyUser $user, Passkey $passkey) use ($tenancy): bool {
                $tenant = $tenancy->tenant();

                if ($tenant === null) {
                    return true;
                }

                return $user instanceof HasTenantAccess && $user->belongsToTenant($tenant);
            },
        );

        $this->app->tag(
            [TenantPasskeyPurger::class],
            TenantExternalStateCleaner::TAG,
        );

        $this->app->booted(function (): void {
            $model = Passkeys::passkeyModel();

            /** @var Passkey $passkey */
            $passkey = new $model;
            $this->tablePolicies->registerGlobal(self::class, $passkey->getTable());
        });
    }
}
