<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Passport;

use Closure;
use Hypervel\Cache\ModelCacheCoordinator;
use Hypervel\Contracts\Cache\Factory;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Passport\Client;
use Hypervel\Passport\PassportCache;
use Hypervel\Tenancy\Models\Scopes\TenantCredentialScope;
use Hypervel\Tenancy\TenancyManager;

class TenantPassportCache extends PassportCache
{
    /**
     * Create the tenant-aware credential cache.
     */
    public function __construct(Factory $cache, Repository $config, ModelCacheCoordinator $coordinator, protected TenancyManager $tenancy)
    {
        parent::__construct($cache, $config, $coordinator);
    }

    /**
     * Identify the visibility of credential lookups in the current request.
     */
    protected function requestScope(): string
    {
        return $this->tenancy->isBypassed() ? 'bypass' : 'tenant:' . $this->tenancy->tenantKey();
    }

    /**
     * Apply the client model's tenant scope when a shared cache hit skips the query.
     */
    public function findClient(string $model, string|int $id, Closure $read): ?Client
    {
        $client = parent::findClient($model, $id, $read);
        $tenant = $this->tenancy->tenantKey();

        if ($client !== null && $tenant !== null && ! $this->tenancy->isBypassed()
            && $client::hasGlobalScope(TenantCredentialScope::class) && $client->getAttribute('tenant_id') !== $tenant) {
            return null;
        }

        return $client;
    }
}
