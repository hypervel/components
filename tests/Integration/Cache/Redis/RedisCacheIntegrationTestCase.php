<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Cache\Redis\TagIndex;
use Hypervel\Cache\RedisStore;
use Hypervel\Contracts\Cache\Repository;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Foundation\Testing\Concerns\RequiresHashFieldExpiration;
use Hypervel\Redis\RedisProxy;
use Hypervel\Support\Facades\Cache;
use Hypervel\Testbench\TestCase;

use function assert;
use function strlen;
use function substr;

/**
 * Shared Redis cache integration setup and assertions.
 */
abstract class RedisCacheIntegrationTestCase extends TestCase
{
    use InteractsWithRedis;
    use RequiresHashFieldExpiration;

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set('cache.default', 'redis');
    }

    /**
     * Get the cache repository.
     */
    protected function cache(): Repository
    {
        return Cache::store('redis');
    }

    /**
     * Get the underlying RedisStore.
     */
    protected function store(): RedisStore
    {
        $store = $this->cache()->getStore();
        assert($store instanceof RedisStore);

        return $store;
    }

    /**
     * Get the store's configured Redis connection for direct verification.
     */
    protected function redis(): RedisProxy
    {
        return $this->redisClient($this->store()->connection()->getName());
    }

    /**
     * Probe the server via the store's configured connection so tests that
     * run against a non-default connection check the correct server.
     *
     * @return array<string, mixed>
     */
    protected function detectedServerInfo(): array
    {
        return $this->redis()->info('server');
    }

    /**
     * Get the cache prefix (includes test prefix).
     */
    protected function getCachePrefix(): string
    {
        return $this->store()->getPrefix();
    }

    protected function indexBucket(string $key): string
    {
        $index = new TagIndex(
            $this->store()->getContext(),
            $this->store()->getSerialization(),
            $this->redis()->isCluster(),
            $this->redis()->keyPrefix(),
        );

        return substr($index->dataKey($key), 0, -strlen('d:' . $key));
    }

    protected function hasForwardField(string $tag, string $key): bool
    {
        return (bool) $this->redis()->hexists($this->indexBucket($key) . 'f:' . $tag, $key);
    }

    /**
     * Assert that a Redis key exists.
     */
    protected function assertRedisKeyExists(string $key, string $message = ''): void
    {
        $this->assertTrue(
            $this->redis()->exists($key) > 0,
            $message ?: "Redis key '{$key}' should exist"
        );
    }

    /**
     * Assert that a Redis key does not exist.
     */
    protected function assertRedisKeyNotExists(string $key, string $message = ''): void
    {
        $this->assertFalse(
            $this->redis()->exists($key) > 0,
            $message ?: "Redis key '{$key}' should not exist"
        );
    }
}
