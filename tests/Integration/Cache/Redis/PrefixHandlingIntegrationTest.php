<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Cache\RedisStore;
use Hypervel\Contracts\Redis\Factory as Redis;

final class PrefixHandlingIntegrationTest extends RedisCacheIntegrationTestCase
{
    private function createStoreWithPrefix(string $cachePrefix, bool $tags = false): RedisStore
    {
        if ($tags) {
            $this->skipIfHashFieldExpirationUnsupported();
        }

        return new RedisStore($this->app->make(Redis::class), $cachePrefix, tags: $tags);
    }

    public function testPutGetWithCustomPrefix(): void
    {
        $store = $this->createStoreWithPrefix('custom:');

        $store->put('test_key', 'test_value', 60);
        $this->assertSame('test_value', $store->get('test_key'));
    }

    public function testPutGetWithEmptyPrefix(): void
    {
        $store = $this->createStoreWithPrefix('');

        $store->put('test_key', 'test_value', 60);
        $this->assertSame('test_value', $store->get('test_key'));
    }

    public function testPutGetWithLongPrefix(): void
    {
        $store = $this->createStoreWithPrefix('very:long:nested:prefix:structure:');

        $store->put('test_key', 'test_value', 60);
        $this->assertSame('test_value', $store->get('test_key'));
    }

    public function testForgetWithCustomPrefix(): void
    {
        $store = $this->createStoreWithPrefix('forget_test:');

        $store->put('key_to_forget', 'value', 60);
        $this->assertSame('value', $store->get('key_to_forget'));

        $store->forget('key_to_forget');
        $this->assertNull($store->get('key_to_forget'));
    }

    public function testDifferentPrefixesAreIsolated(): void
    {
        $store1 = $this->createStoreWithPrefix('app1:');
        $store2 = $this->createStoreWithPrefix('app2:');

        // Same key name in different stores
        $store1->put('shared_key', 'value_from_app1', 60);
        $store2->put('shared_key', 'value_from_app2', 60);

        // Each store sees only its own value
        $this->assertSame('value_from_app1', $store1->get('shared_key'));
        $this->assertSame('value_from_app2', $store2->get('shared_key'));
    }

    public function testForgetOnlyAffectsOwnPrefix(): void
    {
        $store1 = $this->createStoreWithPrefix('app1:');
        $store2 = $this->createStoreWithPrefix('app2:');

        $store1->put('key', 'value1', 60);
        $store2->put('key', 'value2', 60);

        // Forget from store1 only affects store1
        $store1->forget('key');

        $this->assertNull($store1->get('key'));
        $this->assertSame('value2', $store2->get('key'));
    }

    public function testMultipleStoresWithDifferentPrefixes(): void
    {
        $stores = [
            'a' => $this->createStoreWithPrefix('prefix_a:'),
            'b' => $this->createStoreWithPrefix('prefix_b:'),
            'c' => $this->createStoreWithPrefix('prefix_c:'),
        ];

        // Each store writes to same key name
        foreach ($stores as $name => $store) {
            $store->put('common_key', "value_from_{$name}", 60);
        }

        // Each store reads its own value
        foreach ($stores as $name => $store) {
            $this->assertSame("value_from_{$name}", $store->get('common_key'));
        }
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

    public function testSignedIncrementWithCustomPrefix(): void
    {
        $store = $this->createStoreWithPrefix('counter:');

        $store->put('my_counter', 10, 60);

        $newValue = $store->increment('my_counter', 5);
        $this->assertEquals(15, $newValue);

        $newValue = $store->increment('my_counter', -3);
        $this->assertEquals(12, $newValue);
    }

    public function testIncrementIsolatedByPrefix(): void
    {
        $store1 = $this->createStoreWithPrefix('app1:');
        $store2 = $this->createStoreWithPrefix('app2:');

        $store1->put('counter', 100, 60);
        $store2->put('counter', 200, 60);

        $store1->increment('counter', 10);
        $store2->increment('counter', 20);

        $this->assertEquals(110, $store1->get('counter'));
        $this->assertEquals(220, $store2->get('counter'));
    }

    public function testPutManyWithCustomPrefix(): void
    {
        $store = $this->createStoreWithPrefix('batch:');

        $store->putMany([
            'key1' => 'value1',
            'key2' => 'value2',
            'key3' => 'value3',
        ], 60);

        $this->assertSame('value1', $store->get('key1'));
        $this->assertSame('value2', $store->get('key2'));
        $this->assertSame('value3', $store->get('key3'));
    }

    public function testManyRetrievalWithCustomPrefix(): void
    {
        $store = $this->createStoreWithPrefix('many:');

        $store->putMany([
            'a' => '1',
            'b' => '2',
            'c' => '3',
        ], 60);

        $result = $store->many(['a', 'b', 'c', 'nonexistent']);

        $this->assertSame('1', $result['a']);
        $this->assertSame('2', $result['b']);
        $this->assertSame('3', $result['c']);
        $this->assertNull($result['nonexistent']);
    }

    public function testPrefixWithColons(): void
    {
        $store = $this->createStoreWithPrefix('app:v2:prod:');

        $store->put('key', 'value', 60);
        $this->assertSame('value', $store->get('key'));

        $store->forget('key');
        $this->assertNull($store->get('key'));
    }

    public function testPrefixWithNumbers(): void
    {
        $store = $this->createStoreWithPrefix('cache123:');

        $store->put('key', 'value', 60);
        $this->assertSame('value', $store->get('key'));
    }

    public function testPrefixWithUnderscores(): void
    {
        $store = $this->createStoreWithPrefix('my_app_cache_');

        $store->put('key', 'value', 60);
        $this->assertSame('value', $store->get('key'));
    }

    public function testAddWithCustomPrefix(): void
    {
        $store = $this->createStoreWithPrefix('add_test:');

        // First add succeeds
        $result = $store->add('unique_key', 'first_value', 60);
        $this->assertTrue($result);
        $this->assertSame('first_value', $store->get('unique_key'));

        // Second add fails
        $result = $store->add('unique_key', 'second_value', 60);
        $this->assertFalse($result);
        $this->assertSame('first_value', $store->get('unique_key'));
    }

    public function testAddIsolatedByPrefix(): void
    {
        $store1 = $this->createStoreWithPrefix('app1:');
        $store2 = $this->createStoreWithPrefix('app2:');

        // Both can add the same key name
        $this->assertTrue($store1->add('key', 'value1', 60));
        $this->assertTrue($store2->add('key', 'value2', 60));

        $this->assertSame('value1', $store1->get('key'));
        $this->assertSame('value2', $store2->get('key'));
    }

    public function testForeverWithCustomPrefix(): void
    {
        $store = $this->createStoreWithPrefix('forever:');

        $store->forever('permanent_key', 'permanent_value');
        $this->assertSame('permanent_value', $store->get('permanent_key'));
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

    public function testOptPrefixOnlyNoCachePrefix(): void
    {
        // Create store with OPT_PREFIX only (no cache prefix)
        $store = $this->createStoreWithPrefixes('opt:', '');

        $store->put('test_key', 'test_value', 60);
        $this->assertSame('test_value', $store->get('test_key'));

        // Verify actual key structure using an unprefixed connection
        $redis = $this->redisClientWithoutPrefix();
        $this->assertTrue($redis->exists('opt:test_key') > 0);
    }

    public function testBothOptPrefixAndCachePrefix(): void
    {
        // Create store with both OPT_PREFIX and cache prefix
        $store = $this->createStoreWithPrefixes('opt:', 'cache:');

        $store->put('test_key', 'test_value', 60);
        $this->assertSame('test_value', $store->get('test_key'));

        // Verify actual key structure: OPT_PREFIX + cache prefix + key
        $redis = $this->redisClientWithoutPrefix();
        $this->assertTrue($redis->exists('opt:cache:test_key') > 0);
    }

    public function testNoOptPrefixCachePrefixOnly(): void
    {
        // Create store with no OPT_PREFIX, only cache prefix
        $store = $this->createStoreWithPrefixes('', 'cache:');

        $store->put('test_key', 'test_value', 60);
        $this->assertSame('test_value', $store->get('test_key'));

        // Verify actual key structure: cache prefix + key only
        $redis = $this->redisClientWithoutPrefix();
        $this->assertTrue($redis->exists('cache:test_key') > 0);
    }

    public function testNoPrefixesAtAll(): void
    {
        // Create store with no prefixes at all
        $store = $this->createStoreWithPrefixes('', '');

        $store->put('test_key', 'test_value', 60);
        $this->assertSame('test_value', $store->get('test_key'));

        // Verify actual key structure: just the key
        $redis = $this->redisClientWithoutPrefix();
        $this->assertTrue($redis->exists('test_key') > 0);
    }

    public function testOptPrefixIsolation(): void
    {
        // Create two stores with different OPT_PREFIX
        $store1 = $this->createStoreWithPrefixes('app1:', 'cache:');
        $store2 = $this->createStoreWithPrefixes('app2:', 'cache:');

        $store1->put('shared_key', 'from_app1', 60);
        $store2->put('shared_key', 'from_app2', 60);

        // Each store sees its own value
        $this->assertSame('from_app1', $store1->get('shared_key'));
        $this->assertSame('from_app2', $store2->get('shared_key'));

        // Verify in Redis: different keys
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
