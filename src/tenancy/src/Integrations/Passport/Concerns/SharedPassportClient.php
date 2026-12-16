<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Passport\Concerns;

use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Passport\Client;
use Hypervel\Tenancy\Cache\TenantAccessCache;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Integrations\Passport\PassportIntegration;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;

use function is_string;

/**
 * @phpstan-require-extends Client
 * @phpstan-require-implements HasTenantAccess
 */
trait SharedPassportClient
{
    /**
     * Grant this shared client access to a tenant.
     */
    public function grantTenantAccess(TenantContract $tenant): void
    {
        $clientId = $this->getKey();
        $tenantKey = $tenant->getTenantKey();
        $cacheKey = PassportIntegration::sharedClientAccessCacheKey($tenantKey, $clientId);
        $container = Container::getInstance();
        $tenancy = $container->make(TenancyManager::class);
        $target = $tenant instanceof Tenant ? $tenant : $tenantKey;

        $tenancy->forTenant($target, function () use ($container, $tenancy, $tenantKey, $clientId, $cacheKey): void {
            $tenancy->ensureTenantWriteAllowed('oauth_client_tenant');

            $connection = $this->getConnection();
            // Upsert stays idempotent under races while still raising FK errors on every driver.
            $connection->table('oauth_client_tenant')->upsert(
                [['tenant_id' => $tenantKey, 'client_id' => $clientId]],
                ['tenant_id', 'client_id'],
                ['client_id'],
            );

            $container->make(TenantAccessCache::class)->forgetAfterCommit($connection, [$cacheKey]);
        });
    }

    /**
     * Revoke this shared client's access to a tenant.
     */
    public function revokeTenantAccess(TenantContract $tenant): void
    {
        $clientId = $this->getKey();
        $tenantKey = $tenant->getTenantKey();
        $cacheKey = PassportIntegration::sharedClientAccessCacheKey($tenantKey, $clientId);
        $container = Container::getInstance();
        $tenancy = $container->make(TenancyManager::class);
        $target = $tenant instanceof Tenant ? $tenant : $tenantKey;

        $tenancy->forTenant($target, function () use ($container, $tenancy, $tenantKey, $clientId, $cacheKey): void {
            $tenancy->ensureTenantWriteAllowed('oauth_client_tenant');

            $connection = $this->getConnection();
            $connection->table('oauth_client_tenant')
                ->where('tenant_id', $tenantKey)
                ->where('client_id', $clientId)
                ->delete();

            $container->make(TenantAccessCache::class)->forgetAfterCommit($connection, [$cacheKey]);
        });
    }

    /**
     * Determine whether this shared client may access a tenant.
     */
    public function belongsToTenant(TenantContract|string $tenant): bool
    {
        $clientId = $this->getKey();

        if (! is_string($clientId) || $clientId === '') {
            return false;
        }

        $tenantKey = $tenant instanceof TenantContract
            ? $tenant->getTenantKey()
            : $tenant;
        $container = Container::getInstance();

        return $container->make(TenantAccessCache::class)->remember(
            PassportIntegration::sharedClientAccessCacheKey($tenantKey, $clientId),
            fn (): Model => $this,
            fn (): ?true => $container->make(TenancyManager::class)->withoutTenantScope(
                fn (): ?true => $this->getConnection()
                    ->table('oauth_client_tenant')
                    ->useWritePdo()
                    ->where('tenant_id', $tenantKey)
                    ->where('client_id', $clientId)
                    ->exists() ? true : null,
            ),
        ) === true;
    }
}
