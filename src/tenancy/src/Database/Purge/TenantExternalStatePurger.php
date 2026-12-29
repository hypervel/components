<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Purge;

use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Redis\RedisPattern;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Filesystem\TenantFilesystemDriver;
use Hypervel\Tenancy\TenancyManager;
use RuntimeException;

use function is_array;
use function is_string;

class TenantExternalStatePurger
{
    /**
     * Create the tenant external-state purger.
     */
    public function __construct(
        protected Repository $config,
        protected CacheFactory $cache,
        protected RedisFactory $redis,
        protected TenancyManager $tenancy,
        protected TenantFilesystemDriver $filesystems,
    ) {
    }

    /**
     * Delete tenant files before relational credentials disappear.
     */
    public function deleteFiles(Model&Tenant $tenant): void
    {
        $this->filesystems->deleteTenantRoot($tenant);
    }

    /**
     * Delete tenant cache and Redis state.
     */
    public function deleteExternalState(Model&Tenant $tenant): void
    {
        $tenantKey = $tenant->getTenantKey();

        $this->tenancy->forTenant(
            $tenant,
            function (): void {
                foreach (self::tenantCacheStores($this->config->array('cache.stores')) as $name) {
                    if (! $this->cache->store($name)->clear()) {
                        throw new RuntimeException(
                            "Unable to flush tenant cache store [{$name}]. Retry the purge after repairing the cache store.",
                        );
                    }
                }
            },
        );

        $pattern = RedisPattern::escape($this->tenancy->tenantScopedKey('', $tenantKey)) . '*';

        foreach (
            $this->config->array('tenancy.redis.purge_connections') as $connection
        ) {
            $this->redis
                ->connection($connection)
                ->flushByPattern($pattern);
        }
    }

    /**
     * Return every configured tenant cache store.
     *
     * @internal
     * @param array<array-key, mixed> $configurations
     * @return list<string>
     */
    public static function tenantCacheStores(array $configurations): array
    {
        $stores = [];

        foreach ($configurations as $name => $store) {
            if (
                is_string($name)
                && is_array($store)
                && ($store['driver'] ?? null) === 'tenant'
            ) {
                $stores[] = $name;
            }
        }

        return $stores;
    }
}
