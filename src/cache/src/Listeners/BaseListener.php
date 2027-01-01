<?php

declare(strict_types=1);

namespace Hypervel\Cache\Listeners;

use Hypervel\Cache\CacheManager;
use Hypervel\Contracts\Config\Repository;

use function array_filter;
use function is_array;

abstract readonly class BaseListener
{
    public function __construct(
        protected CacheManager $cache,
        protected Repository $config,
    ) {
    }

    /**
     * Get the configured Swoole cache stores.
     *
     * @return array<array-key, array<string, mixed>>
     */
    protected function swooleStores(): array
    {
        if ($this->cache->hasCustomCreator('swoole')) {
            return [];
        }

        return array_filter(
            $this->config->array('cache.stores', []),
            static fn (mixed $store): bool => is_array($store) && ($store['driver'] ?? null) === 'swoole'
        );
    }
}
