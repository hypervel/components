<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Passport\Concerns;

use Hypervel\Container\Container;
use Hypervel\Passport\Client;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\TenantAccessGrantRepository;

/**
 * @phpstan-require-extends Client
 * @phpstan-require-implements HasTenantAccess
 */
trait SharedPassportClient
{
    /**
     * Determine whether this subject may access a tenant.
     */
    public function belongsToTenant(Tenant|string $tenant): bool
    {
        return Container::getInstance()
            ->make(TenantAccessGrantRepository::class)
            ->find($this, $tenant) !== null;
    }
}
