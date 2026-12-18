<?php

declare(strict_types=1);

namespace Hypervel\Scout\Integrations\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Scout\Integrations\Tenancy\Exceptions\TenantScoutException;
use Hypervel\Scout\ScopedSearchKey;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\TenancyManager;

class TenantSearchCredentialIssuer
{
    /**
     * Create the tenant search credential issuer.
     */
    public function __construct(
        protected Repository $config,
        protected ScoutConfiguration $scout,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Issue short-lived native credentials for the current tenant.
     */
    public function issue(): ScopedSearchKey
    {
        $tenant = $this->tenancy->tenant()
            ?? throw TenantContextMissingException::forScoutCredentials();

        if ($tenant->isLandlord()) {
            throw TenantScoutException::credentials(
                'the landlord tenant cannot receive tenant-scoped search credentials.',
            );
        }

        if ($tenant->getTenantStatus() !== TenantStatus::Active) {
            throw TenantScoutException::credentials(
                'the current tenant must be Active.',
            );
        }

        $target = $this->scout->resolveCredentialTarget();

        if ($target === null) {
            throw TenantScoutException::credentials(
                '[scout.tenancy.credentials.models] must expose at least one model.',
            );
        }

        $expiresAt = CarbonImmutable::now()->addSeconds(
            $this->config->integer(
                'scout.tenancy.credentials.ttl_seconds',
                ScoutConfiguration::DEFAULT_CREDENTIAL_TTL_SECONDS,
            ),
        );

        return $target['engine']->scopedSearchKey(
            ScoutConfiguration::TENANT_FIELD,
            $tenant->getTenantKey(),
            $target['indexes'],
            $expiresAt,
        );
    }
}
