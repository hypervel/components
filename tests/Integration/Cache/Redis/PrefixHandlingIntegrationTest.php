<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Cache\RedisStore;
use Hypervel\Contracts\Redis\Factory as Redis;
use PHPUnit\Framework\Attributes\TestWith;

final class PrefixHandlingIntegrationTest extends RedisCacheIntegrationTestCase
{
    private function createStoreWithPrefix(string $cachePrefix, bool $tags = false): RedisStore
    {
        if ($tags) {
            $this->skipIfHashFieldExpirationUnsupported();
        }

        return new RedisStore($this->app->make(Redis::class), $cachePrefix, tags: $tags);
    }

    public function testDifferentPrefixesAreIsolated(): void
    {
        $store1 = $this->createStoreWithPrefix('app1:');
        $store2 = $this->createStoreWithPrefix('app2:');

        $store1->put('shared_key', 'value_from_app1', 60);
        $store2->put('shared_key', 'value_from_app2', 60);

        $this->assertSame('value_from_app1', $store1->get('shared_key'));
        $this->assertSame('value_from_app2', $store2->get('shared_key'));
    }

    public function testForgetOnlyAffectsOwnPrefix(): void
    {
        $store1 = $this->createStoreWithPrefix('app1:');
        $store2 = $this->createStoreWithPrefix('app2:');

        $store1->put('key', 'value1', 60);
        $store2->put('key', 'value2', 60);

        $store1->forget('key');

        $this->assertNull($store1->get('key'));
        $this->assertSame('value2', $store2->get('key'));
    }

    public function testBatchAndSingleOperationsUseTheSameIsolatedKeys(): void
    {
        $first = $this->createStoreWithPrefix('app1:my_app:cache123:long:nested:prefix:');
        $second = $this->createStoreWithPrefix('app2:');
        $first->putMany(['a' => '1', 'b' => '2'], 60);
        $second->put('a', 'other', 60);

        $this->assertSame('1', $first->get('a'));
        $this->assertSame(['a' => '1', 'b' => '2', 'missing' => null], $first->many(['a', 'b', 'missing']));
        $this->assertSame(['a' => 'other', 'b' => null], $second->many(['a', 'b']));
    }

    public function testTaggedOperationsIsolatedByPrefix(): void
    {
        $first = $this->createStoreWithPrefix('app1:', tags: true);
        $second = $this->createStoreWithPrefix('app2:', tags: true);

        $first->put('item', 'from_app1', 60, tags: ['one', 'shared', 'three']);
        $second->put('item', 'from_app2', 60, tags: ['shared']);
        $this->assertSame('from_app1', $first->get('item'));
        $first->invalidateTags(['shared']);
        $this->assertNull($first->get('item'));
        $this->assertSame('from_app2', $second->get('item'));
    }

    public function testIncrementIsolatedByPrefix(): void
    {
        $store1 = $this->createStoreWithPrefix('app1:');
        $store2 = $this->createStoreWithPrefix('app2:');

        $store1->put('counter', 100, 60);
        $store2->put('counter', 200, 60);

        $this->assertSame(110, $store1->increment('counter', 10));
        $this->assertSame(180, $store2->increment('counter', -20));

        $this->assertSame('110', $store1->get('counter'));
        $this->assertSame('180', $store2->get('counter'));
    }

    public function testAddIsolatedByPrefix(): void
    {
        $store1 = $this->createStoreWithPrefix('app1:');
        $store2 = $this->createStoreWithPrefix('app2:');

        $this->assertTrue($store1->add('key', 'value1', 60));
        $this->assertTrue($store2->add('key', 'value2', 60));
        $this->assertFalse($store1->add('key', 'replacement', 60));

        $this->assertSame('value1', $store1->get('key'));
        $this->assertSame('value2', $store2->get('key'));
    }

    public function testForeverIsolatedByPrefix(): void
    {
        $store1 = $this->createStoreWithPrefix('app1:');
        $store2 = $this->createStoreWithPrefix('app2:');

        $store1->forever('key', 'value1');
        $store2->forever('key', 'value2');

        $this->assertSame('value1', $store1->get('key'));
        $this->assertSame('value2', $store2->get('key'));
    }

    private function createStoreWithPrefixes(string $optPrefix, string $cachePrefix): RedisStore
    {
        $connectionName = $this->createRedisConnectionWithPrefix($optPrefix);

        return new RedisStore($this->app->make(Redis::class), $cachePrefix, $connectionName);
    }

    #[TestWith(['opt:', '', 'opt:test_key'])]
    #[TestWith(['opt:', 'cache:', 'opt:cache:test_key'])]
    #[TestWith(['', 'cache:', 'cache:test_key'])]
    #[TestWith(['', '', 'test_key'])]
    public function testClientAndCachePrefixesDetermineTheStoredKey(string $clientPrefix, string $cachePrefix, string $key): void
    {
        $store = $this->createStoreWithPrefixes($clientPrefix, $cachePrefix);
        $store->put('test_key', 'test_value', 60);

        $this->assertSame('test_value', $store->get('test_key'));
        $this->assertSame(1, $this->redisClientWithoutPrefix()->exists($key));
    }

    public function testOptPrefixIsolation(): void
    {
        $store1 = $this->createStoreWithPrefixes('app1:', 'cache:');
        $store2 = $this->createStoreWithPrefixes('app2:', 'cache:');

        $store1->put('shared_key', 'from_app1', 60);
        $store2->put('shared_key', 'from_app2', 60);

        $this->assertSame('from_app1', $store1->get('shared_key'));
        $this->assertSame('from_app2', $store2->get('shared_key'));

        $redis = $this->redisClientWithoutPrefix();
        $this->assertTrue($redis->exists('app1:cache:shared_key') > 0);
        $this->assertTrue($redis->exists('app2:cache:shared_key') > 0);
    }

    public function testClientAndStorePrefixesApplyToDataAndIndexes(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $connection = $this->createRedisConnectionWithPrefix('opt:{app}:');
        $store = new RedisStore($this->app->make(Redis::class), 'cache:', $connection, tags: true);
        $store->putMany(['item1' => 'value1', 'item2' => 'value2'], 60, tags: ['products']);
        $this->assertSame('value1', $store->get('item1'));
        $this->assertSame('value2', $store->get('item2'));

        $redis = $this->redisClientWithoutPrefix();
        $keys = ['d:item1', 'd:item2', 'f:products', 'r:item1', 'r:item2', 'registry'];
        foreach ($keys as $key) {
            $this->assertSame(1, $redis->exists('opt:{app}:cache:_tagged:' . $key));
        }

        $store->invalidateTags(['products']);
        $this->assertNull($store->get('item1'));
        $this->assertNull($store->get('item2'));
        foreach ($keys as $key) {
            $this->assertSame(0, $redis->exists('opt:{app}:cache:_tagged:' . $key));
        }
    }

    protected function tearDownInCoroutine(): void
    {
        $this->cleanupRedisKeysWithPatterns(
            'opt:*',
            'app1:*',
            'app2:*',
            'test_key',
            'cache:*',
        );
    }
}
