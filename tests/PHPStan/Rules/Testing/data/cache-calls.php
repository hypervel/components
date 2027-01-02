<?php

declare(strict_types=1);

namespace CacheCalls;

use Hypervel\Contracts\Cache\Factory;
use Hypervel\Contracts\Cache\Repository;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Support\Facades\Cache;

function inspect(Repository $cache, Store $store, Factory $factory): void
{
    cache('key');
    Cache::driver();
    $factory->driver();
    $cache->forever('key', 'value');
    $cache->setDefaultCacheTime(60);
    $store->forever('key', 'value');
    $cache->put('key', 'value', ttl: null);
    Cache::tags(['catalog']);
    $store->decrement('count');
    $cache->setStore($store);
    $cache->increment('count', -1, tags: ['catalog']);
    $cache->invalidateTags(['catalog']);
    Cache::resolve('catalog');
}
