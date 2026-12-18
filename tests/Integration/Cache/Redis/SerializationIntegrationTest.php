<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Cache\TagMode;
use Hypervel\Redis\RedisConnection;
use PHPUnit\Framework\Attributes\TestWith;
use Redis;

use function defined;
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
    }

    public function testPutManyPreservesNumbersWhenPackingIgnoresThem(): void
    {
        if (! defined('Redis::OPT_PACK_IGNORE_NUMBERS')) {
            $this->markTestSkipped('PhpRedis does not support OPT_PACK_IGNORE_NUMBERS.');
        }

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
