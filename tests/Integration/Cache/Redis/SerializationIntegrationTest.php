<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Redis\RedisConnection;
use Hypervel\Testbench\Attributes\WithConfig;
use PHPUnit\Framework\Attributes\TestWith;

use function array_keys;
use function defined;
use function Hypervel\Coroutine\parallel;
use function serialize;
use function str_repeat;

final class SerializationIntegrationTest extends RedisCacheIntegrationTestCase
{
    #[TestWith(['php'])]
    #[TestWith(['json'])]
    public function testNativeSerializationDistinguishesFalseAndLiteralArraysFromMisses(string $serializer): void
    {
        config(['cache.stores.redis.connection' => $this->createRedisConnectionWithOptions('cache_serialized', [
            'serializer' => $serializer,
            'pack_ignore_numbers' => true,
        ])]);

        $cache = $this->cache();
        $values = ['batch' => false, 'literal' => ['__hypervel_cache_native_value' => 1], 'whole' => 1.0, 'fraction' => 1.2345678901234567];
        $cache->put('single', false, 60);
        $cache->putMany($values, 60);

        $this->assertFalse($cache->get('single', 'missing'));
        $this->assertSame($values + ['missing' => null], $cache->many([...array_keys($values), 'missing']));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    #[TestWith(['native'])]
    #[TestWith(['compression'])]
    public function testBatchAndSingleWritesShareTagMemberships(string $mode): void
    {
        if ($mode === 'compression') {
            $this->configureCompression();
        } else {
            config(['cache.stores.redis.connection' => $this->createRedisConnectionWithOptions('cache_serialized', [
                'serializer' => 'json',
            ])]);
        }

        $this->skipIfHashFieldExpirationUnsupported();
        $cache = $this->cache();
        $values = ['12' => false, '012' => 'other'];
        $this->assertTrue($cache->tryPutMany($values, 60, tags: ['123']));
        $this->assertFalse($cache->get('12', 'missing'));
        $this->assertSame('other', $cache->get('012'));
        $this->assertSame($values, $cache->getMany(['12', '012']));

        $this->assertSame(0, $this->store()->flushStaleTags()['orphans_removed']);
        $this->assertTrue($this->hasForwardField('123', '12'));
        $cache->put('12', 'replacement', 60, tags: ['current']);
        $cache->forget('012');
        $this->assertSame(2, $this->store()->flushStaleTags()['orphans_removed']);
        $this->assertFalse($this->hasForwardField('123', '12'));
        $this->assertFalse($this->hasForwardField('123', '012'));
        $cache->invalidateTags(['123']);
        $this->assertSame('replacement', $cache->get('12'));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    #[TestWith(['app:'])]
    #[TestWith(['{app}:'])]
    public function testRespectsExistingHashTagsWithNativeSerialization(string $prefix): void
    {
        $connection = $this->createRedisConnectionWithOptions('cache_serialized', [
            'serializer' => 'php',
            'prefix' => $prefix,
        ], maxConnections: 1);
        config(['cache.stores.redis.connection' => $connection]);
        $this->skipIfHashFieldExpirationUnsupported();
        $store = $this->store();
        $store->put('{one}:reused', 'old', 60, tags: ['old', 'prune', '0']);
        $store->invalidateTags(['old']);
        $store->put('{one}:reused', 'new', 60, tags: ['new']);

        $values = ['{one}:a' => false, 'plain' => 'plain', '{two}:b' => 2, '{one}:c' => [3], '{}{one}:d' => 4];
        $store->putMany($values, 60, tags: ['0']);
        $this->assertSame($values, $store->many(array_keys($values)));
        foreach ($values as $key => $value) {
            $this->assertTrue($this->hasForwardField('0', $key));
        }

        $store->invalidateTags(['0']);
        $this->assertSame(1, $store->flushStaleTags()['orphans_removed']);
        $this->assertSame(['new'], $this->redis()->sMembers($this->indexBucket('{one}:reused') . 'registry'));
        $this->assertSame('new', $store->get('{one}:reused'));
        $this->assertNull($store->get('{one}:a'));
        $this->assertNull($store->get('plain'));
    }

    #[TestWith(['putMany'])]
    #[TestWith(['put'])]
    #[TestWith(['add'])]
    #[TestWith(['forever'])]
    public function testCacheWritesApplyCompressionWithoutANativeSerializer(string $operation): void
    {
        $this->configureCompression();

        if ($operation !== 'putMany') {
            config(['cache.stores.redis.tags' => true]);
            $this->skipIfHashFieldExpirationUnsupported();
        }

        $cache = $this->cache();
        $value = str_repeat('cache-value', 100);

        $this->assertTrue(match ($operation) {
            'putMany' => $cache->tryPutMany(['compressed' => $value], 60),
            'put' => $cache->tryPut('compressed', $value, 60, tags: ['compressed']),
            'add' => $cache->add('compressed', $value, 60, tags: ['compressed']),
            'forever' => $cache->tryPut('compressed', $value, ttl: null, tags: ['compressed']),
        });

        $redis = $this->redis();
        $key = $operation === 'putMany' ? $this->getCachePrefix() . 'compressed' : $this->indexBucket('compressed') . 'd:compressed';
        $expected = $redis->withConnection(
            static fn (RedisConnection $connection): string => $connection->pack([serialize($value)])[0],
        );

        // Round trips also succeed for uncompressed bytes, so inspect the stored representation.
        $this->assertSame($expected, $redis->withoutSerializationOrCompression(static fn (): mixed => $redis->get($key)));
        $this->assertSame($value, $this->cache()->get('compressed'));
    }

    #[TestWith(['native'])]
    #[TestWith(['compression'])]
    #[WithConfig('cache.stores.redis.tags', true)]
    public function testIndexedAddPreservesConfiguredSerialization(string $mode): void
    {
        if ($mode === 'compression') {
            $this->configureCompression(ignoreNumbers: true);
        } else {
            config(['cache.stores.redis.connection' => $this->createRedisConnectionWithOptions('cache_serialized', [
                'serializer' => 'php',
                'pack_ignore_numbers' => true,
            ])]);
        }

        $this->skipIfHashFieldExpirationUnsupported();
        $cache = $this->cache();
        $value = ['content' => str_repeat('cache-value', 100)];

        $this->assertTrue($cache->add('key', $value, 60, tags: ['serialized']));
        $this->assertTrue($cache->add('fraction', 1.2345678901234567, 60));
        $this->assertSame(1.2345678901234567, $cache->get('fraction'));

        $redis = $this->redis();
        $key = $this->indexBucket('key') . 'd:key';
        $expected = $redis->withConnection(
            static fn (RedisConnection $connection): string => $connection->pack([$mode === 'native' ? $value : serialize($value)])[0],
        );

        $this->assertSame($expected, $redis->withoutSerializationOrCompression(static fn (): mixed => $redis->get($key)));
        $this->assertSame($value, $cache->get('key'));

        $tag = $this->indexBucket('key') . 'f:serialized';
        $cache->put('key', $value, 60, tags: ['serialized']);
        $cache->touch('key', 120);
        $this->assertSame(1, $redis->hLen($tag));

        $cache->forget('key');
        $this->store()->flushStaleTags();
        $this->assertSame(0, $redis->hLen($tag));

        $cache->put('key', $value, ttl: null, tags: ['serialized']);
        $cache->invalidateTags(['serialized']);
        $this->assertNull($cache->get('key'));
        $this->assertSame(0, $redis->hLen($tag));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testConcurrentTagFlushesRemoveSharedCountersWithOneJsonConnection(): void
    {
        $connection = $this->createRedisConnectionWithOptions('counters', [
            'serializer' => 'json',
            'pack_ignore_numbers' => true,
        ], maxConnections: 1);
        config(['cache.stores.redis.connection' => $connection]);
        $this->skipIfHashFieldExpirationUnsupported();
        $cache = $this->cache();
        $cache->put('unrelated', ['keep' => true], 60, tags: ['other']);
        $this->assertTrue($cache->add('visits', 1, 60, tags: ['left', 'right']));
        $this->assertSame(2, $cache->increment('visits'));
        $this->assertSame(2, $cache->get('visits'));

        parallel([
            fn () => $cache->invalidateTags(['left']),
            fn () => $cache->invalidateTags(['right']),
        ]);

        $this->assertNull($cache->get('visits'));
        $this->assertRedisKeyNotExists($this->indexBucket('visits') . 'f:left');
        $this->assertRedisKeyNotExists($this->indexBucket('visits') . 'f:right');
        $this->assertSame(1, $this->store()->flushStaleTags()['hashes_scanned']);
        $this->assertSame(['keep' => true], $cache->get('unrelated'));
    }

    public function testPutManyPreservesNumbersWhenPackingIgnoresThem(): void
    {
        $this->configureCompression(ignoreNumbers: true);

        $this->assertTrue($this->cache()->tryPutMany(['counter' => 5], 60));

        $redis = $this->redis();
        $key = $this->getCachePrefix() . 'counter';

        $this->assertSame('5', $redis->withoutSerializationOrCompression(static fn (): mixed => $redis->get($key)));
        $this->assertSame(6, $this->cache()->increment('counter'));
    }

    /**
     * Configure compression on a fresh connection before resolving the cache store.
     */
    protected function configureCompression(bool $ignoreNumbers = false): void
    {
        if (! defined('Redis::COMPRESSION_LZF')) {
            $this->markTestSkipped('Redis extension is not configured to support the lzf compression.');
        }

        $options = [
            'serializer' => 'none',
            'compression' => 'lzf',
        ];

        if ($ignoreNumbers) {
            $options['pack_ignore_numbers'] = true;
        }

        config(['cache.stores.redis.connection' => $this->createRedisConnectionWithOptions('cache_compressed', $options)]);
    }
}
