<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Cache\TagMode;
use Hypervel\Redis\RedisConnection;
use PHPUnit\Framework\Attributes\TestWith;
use Redis;

use function array_diff;
use function array_keys;
use function array_values;
use function defined;
use function Hypervel\Coroutine\parallel;
use function iterator_to_array;
use function serialize;
use function str_repeat;

class SerializationIntegrationTest extends RedisCacheIntegrationTestCase
{
    #[TestWith([Redis::SERIALIZER_PHP])]
    #[TestWith([Redis::SERIALIZER_JSON])]
    public function testNativeSerializationDistinguishesFalseAndLiteralArraysFromMisses(int $serializer): void
    {
        config(['cache.stores.redis.connection' => $this->createRedisConnectionWithOptions('cache_serialized', [
            'serializer' => $serializer,
        ])]);

        $cache = $this->cache();
        $literal = ['__hypervel_cache_native_value' => null];
        $cache->put('single', false, 60);
        $cache->putMany(['batch' => false, 'literal' => $literal], 60);

        $this->assertFalse($cache->get('single', 'missing'));
        $this->assertSame(['batch' => false, 'literal' => $literal, 'missing' => null], $cache->many(['batch', 'literal', 'missing']));
    }

    public function testAnyTagItemsIncludeFalseWithNativeSerialization(): void
    {
        config(['cache.stores.redis.connection' => $this->createRedisConnectionWithOptions('cache_serialized', [
            'serializer' => Redis::SERIALIZER_PHP,
        ])]);
        $this->setTagMode(TagMode::Any);
        $tagged = $this->cache()->tags(['flags']);
        $tagged->put('enabled', false, 60);

        $this->assertSame(['enabled' => false], iterator_to_array($tagged->items()));
    }

    #[TestWith(['native'])]
    #[TestWith(['compression'])]
    public function testAnyModeBatchAndSingleWritesShareTagMemberships(string $mode): void
    {
        if ($mode === 'compression') {
            $this->configureCompression();
        } else {
            config(['cache.stores.redis.connection' => $this->createRedisConnectionWithOptions('cache_serialized', [
                'serializer' => Redis::SERIALIZER_JSON,
            ])]);
        }

        $this->setTagMode(TagMode::Any);
        $old = $this->store()->tags([123]);
        $new = $this->cache()->tags(['current']);
        $this->assertTrue($old->putMany(['12' => false, '012' => 'other'], 60));
        $this->assertFalse($this->cache()->get('12', 'missing'));
        $this->assertSame('other', $this->cache()->get('012'));
        $items = iterator_to_array($this->cache()->tags(['123'])->items());
        $this->assertFalse($items['12']);
        $this->assertSame('other', $items['012']);
        $this->store()->flushStaleTags();
        $this->assertTrue($this->anyModeTagHasEntry('123', '12'));

        $new->put('12', 'replacement', 60);
        $this->cache()->forget('012');
        $this->assertFalse($this->anyModeTagHasEntry('123', '12'));
        $this->assertFalse($this->anyModeTagHasEntry('123', '012'));
        $old->flush();
        $this->assertSame('replacement', $this->cache()->get('12'));
    }

    #[TestWith(['app:'])]
    #[TestWith(['{app}:'])]
    public function testAnyModeRespectsExistingHashTagsWithNativeSerialization(string $prefix): void
    {
        $connection = $this->createRedisConnectionWithOptions('cache_serialized', [
            'serializer' => Redis::SERIALIZER_PHP,
        ], maxConnections: 1);
        config([
            "database.redis.{$connection}.prefix" => $prefix,
            'cache.stores.redis.connection' => $connection,
        ]);
        $this->setTagMode(TagMode::Any);

        $store = $this->store();
        $store->tags(['old', 'prune', '0'])->put('{one}:reused', 'old', 60);
        $store->tags(['old'])->flush();
        $store->tags(['new'])->put('{one}:reused', 'new', 60);

        $values = ['{one}:a' => false, 'plain' => 'plain', '{two}:b' => 2, '{one}:c' => [3], '{}{one}:d' => 4];
        $tagged = $store->tags(['0']);
        $tagged->putMany($values, 60);
        $fields = $this->redis()->hkeys($this->anyModeTagKey('0'));
        $keys = array_values(array_diff($fields, ['{one}:reused']));
        $this->assertSame($keys, iterator_to_array($tagged->getTags()->entries(), false));
        $items = iterator_to_array($tagged->items());
        $this->assertSame($keys, array_keys($items));
        $this->assertEqualsCanonicalizing(array_keys($values), $keys);
        foreach ($values as $key => $value) {
            $this->assertSame($value, $items[$key]);
        }

        $tagged->flush();
        $this->assertSame(2, $this->redis()->zcard($this->anyModeRegistryKey()));
        $this->assertSame(1, $store->flushStaleTags()['orphans_removed']);
        $this->assertSame(['new'], $this->redis()->zrange($this->anyModeRegistryKey(), 0, -1));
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
            $this->setTagMode(TagMode::Any);
        }

        $cache = $operation === 'putMany' ? $this->cache() : $this->cache()->tags(['compressed']);
        $value = str_repeat('cache-value', 100);

        $this->assertTrue(match ($operation) {
            'putMany' => $cache->putMany(['compressed' => $value], 60),
            'put' => $cache->put('compressed', $value, 60),
            'add' => $cache->add('compressed', $value, 60),
            'forever' => $cache->forever('compressed', $value),
        });

        $redis = $this->redis();
        $key = $this->getCachePrefix() . 'compressed';
        $expected = $redis->withConnection(
            static fn (RedisConnection $connection): string => $connection->pack([serialize($value)])[0],
        );

        // Round trips also succeed for uncompressed bytes, so inspect the stored representation.
        $this->assertSame($expected, $redis->withoutSerializationOrCompression(static fn (): mixed => $redis->get($key)));
        $this->assertSame($value, $this->cache()->get('compressed'));
    }

    #[TestWith(['native'])]
    #[TestWith(['compression'])]
    public function testAllModeAddPreservesConfiguredSerialization(string $mode): void
    {
        if ($mode === 'compression') {
            $this->configureCompression();
        } else {
            config(['cache.stores.redis.connection' => $this->createRedisConnectionWithOptions('cache_serialized', [
                'serializer' => Redis::SERIALIZER_PHP,
            ])]);
        }

        $this->setTagMode(TagMode::All);
        $cache = $this->cache()->tags(['serialized']);
        $value = ['content' => str_repeat('cache-value', 100)];

        $this->assertTrue($cache->add('key', $value, 60));

        $redis = $this->redis();
        $key = $this->getCachePrefix() . $cache->taggedItemKey('key');
        $expected = $redis->withConnection(
            static fn (RedisConnection $connection): string => $connection->pack([$mode === 'native' ? $value : serialize($value)])[0],
        );

        $this->assertSame($expected, $redis->withoutSerializationOrCompression(static fn (): mixed => $redis->get($key)));
        $this->assertSame($value, $cache->get('key'));

        $tag = $this->allModeTagKey('serialized');
        $cache->put('key', $value, 60);
        $cache->touch('key', 120);
        $this->assertSame(1, $redis->zCard($tag));

        $cache->forget('key');
        $this->store()->flushStaleTags();
        $this->assertSame(0, $redis->zCard($tag));

        $cache->forever('key', $value);
        $cache->flush();
        $this->assertNull($cache->get('key'));
        $this->assertSame(0, $redis->zCard($tag));
    }

    public function testConcurrentTagFlushesRemoveSharedCountersWithOneJsonConnection(): void
    {
        $connection = $this->createRedisConnectionWithOptions('counters', [
            'serializer' => Redis::SERIALIZER_JSON,
            'pack_ignore_numbers' => true,
        ], maxConnections: 1);
        config(['cache.stores.redis.connection' => $connection]);
        $this->setTagMode(TagMode::Any);
        $cache = $this->cache();
        $cache->tags(['other'])->put('unrelated', ['keep' => true], 60);
        $counter = $cache->tags(['left', 'right']);
        $this->assertTrue($counter->add('visits', 1, 60));
        $this->assertSame(2, $counter->increment('visits'));
        $this->assertSame(2, $cache->get('visits'));

        $this->assertSame([true, true], parallel([
            fn (): bool => $cache->tags(['left'])->flush(),
            fn (): bool => $cache->tags(['right'])->flush(),
        ]));

        $this->assertNull($cache->get('visits'));
        $this->assertRedisKeyNotExists($this->anyModeTagKey('left'));
        $this->assertRedisKeyNotExists($this->anyModeTagKey('right'));
        $this->assertSame(['other'], array_keys($this->getAnyModeRegistry()));
        $this->assertSame(['keep' => true], $cache->get('unrelated'));
    }

    public function testPutManyPreservesNumbersWhenPackingIgnoresThem(): void
    {
        $this->configureCompression(ignoreNumbers: true);

        $this->assertTrue($this->cache()->putMany(['counter' => 5], 60));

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
            'serializer' => Redis::SERIALIZER_NONE,
            'compression' => Redis::COMPRESSION_LZF,
        ];

        if ($ignoreNumbers) {
            $options['pack_ignore_numbers'] = true;
        }

        config(['cache.stores.redis.connection' => $this->createRedisConnectionWithOptions('cache_compressed', $options)]);
    }
}
