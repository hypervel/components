<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Purge;

use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Redis\Limiters\ConcurrencyLimiter;
use Hypervel\Redis\Operations\FlushByPattern;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisPattern;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Filesystem\TenantFilesystemDriver;
use Hypervel\Tenancy\TenancyManager;
use RuntimeException;

use function is_array;
use function is_string;
use function str_starts_with;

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
                foreach ($this->tenantCacheStores() as $name) {
                    $store = $this->cache->store($name);
                    if (! $store->clear() || ! $store->flushLocks()) {
                        throw new RuntimeException(
                            "Unable to flush tenant cache store [{$name}]. Retry the purge after repairing the cache store.",
                        );
                    }
                }
            },
        );

        $prefix = $this->tenancy->tenantScopedKey('', $tenantKey);
        $tagged = ConcurrencyLimiter::EXPLICIT_HASH_TAG_SLOT_STEM . $prefix;
        $generated = ConcurrencyLimiter::GENERATED_HASH_TAG_SLOT_STEM . $prefix;
        $pattern = '*' . RedisPattern::escape($prefix) . '*';
        $belongsToTenant = static fn (string $key): bool => str_starts_with($key, $prefix)
            || str_starts_with($key, $tagged)
            || str_starts_with($key, $generated);

        foreach ($this->config->array('tenancy.redis.purge_connections') as $name) {
            $this->redis->connection($name)->ensureNotQueueing()->withConnection(
                static fn (RedisConnection $connection): int => (new FlushByPattern($connection))->execute($pattern, $belongsToTenant),
                transform: false,
            );
        }
    }

    /**
     * Return every configured tenant cache store.
     *
     * @return list<string>
     */
    protected function tenantCacheStores(): array
    {
        $stores = [];

        foreach ($this->config->array('cache.stores') as $name => $store) {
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
