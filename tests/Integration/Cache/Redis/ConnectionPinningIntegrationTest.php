<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Redis\Pool\PoolManager;
use Hypervel\Support\Facades\Cache;
use Hypervel\Testbench\Attributes\WithConfig;
use PHPUnit\Framework\Attributes\TestWith;

use function array_column;
use function Hypervel\Coroutine\parallel;

/**
 * Integration tests for Redis connection pinning.
 *
 * Verifies explicit connection pinning and that repository callbacks do not
 * retain a connection while running arbitrary user code.
 */
class ConnectionPinningIntegrationTest extends RedisCacheIntegrationTestCase
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $config->set('cache.serializable_classes', [RedisCacheLookupOnWakeup::class]);
        $connection = $config->string('cache.stores.redis.connection');
        $connections = $config->array('database.redis');
        $connections[$connection]['pool']['min_retained_connections'] = 1;
        $connections[$connection]['pool']['max_connections'] = 1;
        $connections[$connection]['pool']['wait_timeout'] = 0.25;
        $config->set('database.redis', $connections);
    }

    public function testRestoringCachedObjectsCanReadFromTheSamePool(): void
    {
        Cache::put('label', 'ready', 60);
        Cache::put('item', new RedisCacheLookupOnWakeup, 60);

        $this->assertSame('ready', Cache::get('item')->label);
        $this->assertSame('ready', Cache::many(['item'])['item']->label);
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testIndexedBatchRestoresObjectsOutsideTheBorrowedConnection(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $cache = $this->cache();
        $cache->putMany(['a' => new RedisCacheLookupOnWakeup, 'b' => new RedisCacheLookupOnWakeup], 60, tags: ['items']);
        $cache->put('label', 'first', 60);
        $this->assertSame('first', $cache->get('a')->label);
        $cache->put('label', 'second', 60);
        $this->assertSame(['second', 'second'], array_column($cache->getMany(['a', 'b']), 'label'));
    }

    public function testWithPinnedConnectionReusesConnection(): void
    {
        $store = $this->store();
        $pool = $this->app->make(PoolManager::class)->pool($store->connection()->getName());

        // Multiple operations inside a pinned scope should all succeed
        // using a single pool connection
        $result = $store->withPinnedConnection(function () use ($store, $pool) {
            $this->assertSame(1, $pool->getBorrowedCount());
            $store->put('pinned_key_1', 'value_1', 60);
            $store->put('pinned_key_2', 'value_2', 60);

            return [
                $store->get('pinned_key_1'),
                $store->get('pinned_key_2'),
            ];
        });

        $this->assertSame(['value_1', 'value_2'], $result);
        $this->assertSame(0, $pool->getBorrowedCount());
    }

    public function testWithPinnedConnectionIsReentrant(): void
    {
        $store = $this->store();
        $pool = $this->app->make(PoolManager::class)->pool($store->connection()->getName());

        $result = $store->withPinnedConnection(function () use ($store, $pool) {
            $store->put('outer_key', 'outer_value', 60);

            // Nested pin should not double-release
            $result = $store->withPinnedConnection(function () use ($store, $pool) {
                $this->assertSame(1, $pool->getBorrowedCount());
                $store->put('inner_key', 'inner_value', 60);

                return $store->get('outer_key') . ':' . $store->get('inner_key');
            });

            $this->assertSame(1, $pool->getBorrowedCount());

            return $result;
        });

        $this->assertSame('outer_value:inner_value', $result);
        $this->assertSame(0, $pool->getBorrowedCount());

        // Both keys should still be accessible after the pinned scope
        $this->assertSame('outer_value', Cache::get('outer_key'));
        $this->assertSame('inner_value', Cache::get('inner_key'));
    }

    public function testRememberReleasesItsConnectionBeforeInvokingTheCallback(): void
    {
        $callCount = 0;

        $result = Cache::remember('pinned_remember', 60, function () use (&$callCount) {
            ++$callCount;

            [$stored] = parallel([
                fn (): bool => Cache::tryPut('remember_callback_key', 'callback_value', 60),
            ]);

            $this->assertTrue($stored);

            return 'computed_value';
        });

        $this->assertSame('computed_value', $result);
        $this->assertSame(1, $callCount);
        $this->assertSame('callback_value', Cache::get('remember_callback_key'));

        // Second call should return cached value
        $result = Cache::remember('pinned_remember', 60, function () use (&$callCount) {
            ++$callCount;

            return 'new_value';
        });

        $this->assertSame('computed_value', $result);
        $this->assertSame(1, $callCount);
    }

    public function testRememberWithNullLifetimeReleasesItsConnectionBeforeInvokingTheCallback(): void
    {
        $callCount = 0;

        $result = Cache::remember('pinned_forever', null, function () use (&$callCount) {
            ++$callCount;

            [$stored] = parallel([
                fn (): bool => Cache::tryPut('remember_forever_callback_key', 'callback_value', 60),
            ]);

            $this->assertTrue($stored);

            return 'forever_value';
        });

        $this->assertSame('forever_value', $result);
        $this->assertSame(1, $callCount);
        $this->assertSame('callback_value', Cache::get('remember_forever_callback_key'));

        // Second call should return cached value
        $result = Cache::remember('pinned_forever', null, function () use (&$callCount) {
            ++$callCount;

            return 'new_value';
        });

        $this->assertSame('forever_value', $result);
        $this->assertSame(1, $callCount);
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    #[WithConfig('cache.stores.redis.prefix', '{bulk}:')]
    #[TestWith([60])]
    #[TestWith([null])]
    public function testInvalidationScansAndDeletesChunksWithOnePooledConnection(?int $ttl): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $cache = $this->cache();
        $items = [];
        for ($index = 1; $index <= 1001; ++$index) {
            $items['bulk:' . $index] = 'value:' . $index;
        }

        $cache->putMany($items, $ttl, tags: ['bulk']);
        $this->assertSame(1001, $this->redis()->hLen('{bulk}:_tagged:f:bulk'));
        $this->assertSame('value:1', $cache->get('bulk:1'));
        $cache->invalidateTags(['bulk']);
        $this->assertNull($cache->get('bulk:1'));
        $this->assertNull($cache->get('bulk:1001'));
        $this->assertRedisKeyNotExists('{bulk}:_tagged:f:bulk');
        $this->assertRedisKeyNotExists('{bulk}:_tagged:registry');
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testIndexedWritesAndPruningWorkWithOnePooledConnection(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $cache = $this->cache();
        $this->assertTrue($cache->add('key', 1, 60, tags: ['values']));
        $this->assertTrue($cache->tryPut('key', 2, 60, tags: ['values']));
        $this->assertTrue($cache->tryPut('key', 3, null, tags: ['values']));
        $this->assertSame(5, $cache->increment('key', 2, tags: ['values']));
        $this->assertSame(4, $cache->increment('key', -1, tags: ['values']));
        $this->assertTrue($cache->touch('key', 120));
        $cache->forget('key');

        $result = $this->store()->flushStaleTags();
        $this->assertSame(1, $result['orphans_removed']);
        $this->assertSame(1, $result['orphaned_tags_removed']);
    }
}

class RedisCacheLookupOnWakeup
{
    public string $label;

    public function __wakeup(): void
    {
        $this->label = Cache::get('label');
    }
}
