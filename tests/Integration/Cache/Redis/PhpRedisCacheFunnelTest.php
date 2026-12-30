<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Contracts\Limiters\RefreshableLease;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Support\Facades\Cache;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use Redis;

use function defined;

/**
 * PhpRedis does not serialize Lua arguments. Funnel acquisition must pack
 * the owner with the same options used to compare it on release.
 */
#[WithConfig('cache.stores.redis.connection', 'default')]
#[WithConfig('cache.stores.redis.lock_connection', 'lock-test')]
class PhpRedisCacheFunnelTest extends TestCase
{
    use InteractsWithRedis;

    public function testFunnelReleasesSlotWithoutSerializationAndCompression(): void
    {
        $this->createRedisConnectionWithOptions('lock-test', [
            'serializer' => Redis::SERIALIZER_NONE,
        ]);

        $this->assertFunnelAcquiresAndReleases();
    }

    public function testFunnelReleasesSlotWithPhpSerialization(): void
    {
        $this->createRedisConnectionWithOptions('lock-test', [
            'serializer' => Redis::SERIALIZER_PHP,
        ]);

        $this->assertFunnelAcquiresAndReleases();
    }

    public function testFunnelReleasesSlotWithJsonSerialization(): void
    {
        $this->createRedisConnectionWithOptions('lock-test', [
            'serializer' => Redis::SERIALIZER_JSON,
        ]);

        $this->assertFunnelAcquiresAndReleases();
    }

    public function testFunnelReleasesSlotWithIgbinarySerialization(): void
    {
        if (! defined('Redis::SERIALIZER_IGBINARY')) {
            $this->markTestSkipped('Redis extension is not configured to support the igbinary serializer.');
        }

        $this->createRedisConnectionWithOptions('lock-test', [
            'serializer' => Redis::SERIALIZER_IGBINARY,
        ]);

        $this->assertFunnelAcquiresAndReleases();
    }

    public function testFunnelReleasesSlotWithMsgpackSerialization(): void
    {
        if (! defined('Redis::SERIALIZER_MSGPACK')) {
            $this->markTestSkipped('Redis extension is not configured to support the msgpack serializer.');
        }

        $this->createRedisConnectionWithOptions('lock-test', [
            'serializer' => Redis::SERIALIZER_MSGPACK,
        ]);

        $this->assertFunnelAcquiresAndReleases();
    }

    public function testFunnelReleasesSlotWithLzfCompression(): void
    {
        if (! defined('Redis::COMPRESSION_LZF')) {
            $this->markTestSkipped('Redis extension is not configured to support the lzf compression.');
        }

        $this->createRedisConnectionWithOptions('lock-test', [
            'serializer' => Redis::SERIALIZER_NONE,
            'compression' => Redis::COMPRESSION_LZF,
        ]);

        $this->assertFunnelAcquiresAndReleases();
    }

    public function testFunnelReleasesSlotWithZstdCompression(): void
    {
        if (! defined('Redis::COMPRESSION_ZSTD')) {
            $this->markTestSkipped('Redis extension is not configured to support the zstd compression.');
        }

        $this->createRedisConnectionWithOptions('lock-test', [
            'serializer' => Redis::SERIALIZER_NONE,
            'compression' => Redis::COMPRESSION_ZSTD,
            'compression_level' => Redis::COMPRESSION_ZSTD_DEFAULT,
        ]);

        $this->assertFunnelAcquiresAndReleases();
    }

    public function testFunnelReleasesSlotWithLz4Compression(): void
    {
        if (! defined('Redis::COMPRESSION_LZ4')) {
            $this->markTestSkipped('Redis extension is not configured to support the lz4 compression.');
        }

        $this->createRedisConnectionWithOptions('lock-test', [
            'serializer' => Redis::SERIALIZER_NONE,
            'compression' => Redis::COMPRESSION_LZ4,
            'compression_level' => 1,
        ]);

        $this->assertFunnelAcquiresAndReleases();
    }

    public function testFunnelReleasesSlotWithSerializationAndCompression(): void
    {
        if (! defined('Redis::COMPRESSION_LZF')) {
            $this->markTestSkipped('Redis extension is not configured to support the lzf compression.');
        }

        $this->createRedisConnectionWithOptions('lock-test', [
            'serializer' => Redis::SERIALIZER_PHP,
            'compression' => Redis::COMPRESSION_LZF,
        ]);

        $this->assertFunnelAcquiresAndReleases();
    }

    /**
     * Assert that Cache::funnel() acquires a slot, runs the callback, and releases
     * the slot cleanly — verified by a second consecutive call under block(0)
     * succeeding immediately.
     *
     * If the owner-packing fix is missing (raw $id stored in Lua, packed compared
     * in RedisLock::release()), the second call throws LimiterTimeoutException
     * because the slot from the first call was never actually released.
     */
    protected function assertFunnelAcquiresAndReleases(): void
    {
        $repository = Cache::store('redis');
        $repository->lock('{test}1')->forceRelease();

        $first = $repository->funnel('{test}')
            ->limit(1)
            ->releaseAfter(60)
            ->block(0)
            ->then(fn () => 'first');

        $this->assertSame('first', $first);

        $second = $repository->funnel('{test}')
            ->limit(1)
            ->releaseAfter(60)
            ->block(0)
            ->then(fn () => 'second');

        $this->assertSame('second', $second);

        $lease = $repository->funnel('{test}')
            ->limit(1)
            ->releaseAfter(60)
            ->block(0)
            ->acquire();

        try {
            $this->assertInstanceOf(RefreshableLease::class, $lease);
            $this->assertTrue($lease->refresh());
        } finally {
            $lease->release();
        }

        $repository->lock('{test}1')->forceRelease();
    }
}
