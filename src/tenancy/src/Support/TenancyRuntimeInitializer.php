<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Support;

use Hypervel\Tenancy\Integrations\Grpc\GrpcIntegration;
use Hypervel\Tenancy\Integrations\Oidc\OidcIntegration;
use Hypervel\Tenancy\Integrations\Passport\PassportIntegration;
use Hypervel\Tenancy\Integrations\Permission\PermissionIntegration;
use Hypervel\Tenancy\Integrations\Saloon\SaloonIntegration;
use Hypervel\Tenancy\Integrations\Sanctum\SanctumIntegration;
use Hypervel\Tenancy\Integrations\Scout\ScoutIntegration;
use Hypervel\Tenancy\Integrations\Sentry\SentryIntegration;
use Hypervel\Tenancy\Integrations\Telescope\TelescopeIntegration;

class TenancyRuntimeInitializer
{
    /**
     * Create the tenancy runtime initializer for unmigrated optional integrations.
     */
    public function __construct(
        protected GrpcIntegration $grpc,
        protected SaloonIntegration $saloon,
        protected SanctumIntegration $sanctum,
        protected PassportIntegration $passport,
        protected OidcIntegration $oidc,
        protected PermissionIntegration $permission,
        protected TelescopeIntegration $telescope,
        protected SentryIntegration $sentry,
        protected ScoutIntegration $scout,
    ) {
    }

    /**
     * Initialize config-dependent optional integrations that have not moved to their owning packages.
     */
    public function initialize(): void
    {
        $this->grpc->initialize();
        $this->saloon->initialize();
        $this->sanctum->initialize();
        $this->passport->initialize();
        $this->oidc->initialize();
        $this->permission->initialize();
        $this->telescope->initialize();
        $this->sentry->initialize();
        // Package cleaners may need several passes. Register Scout last to avoid erasing indexes on every pass.
        $this->scout->initialize();
    }
}
