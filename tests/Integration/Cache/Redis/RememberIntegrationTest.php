<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Support\Facades\Cache;
use Hypervel\Testbench\Attributes\WithConfig;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class RememberIntegrationTest extends RedisCacheIntegrationTestCase
{
    #[TestWith([60, false])]
    #[TestWith([null, false])]
    #[TestWith([60, true])]
    #[TestWith([null, true])]
    public function testRememberUsesExistingValuesUntilInvalidation(?int $ttl, bool $indexed): void
    {
        config(['cache.stores.redis.tags' => $indexed]);
        if ($indexed) {
            $this->skipIfHashFieldExpirationUnsupported();
        }

        $this->assertSame('plain', Cache::remember('plain', $ttl, fn () => 'plain'));
        $this->assertSame('plain', Cache::get('plain'));
        if ($indexed) {
            $tags = ['one', 'two', 'three'];
            $this->assertSame('first', Cache::remember('key', $ttl, fn () => 'first', tags: $tags));
            $this->assertSame('first', Cache::get('key'));
            $this->assertSame('first', Cache::remember('key', $ttl, fn () => self::fail(), tags: ['other']));
            Cache::invalidateTags(['two']);
            $this->assertNull(Cache::get('key'));
            $this->assertSame('refilled', Cache::remember('key', $ttl, fn () => 'refilled', tags: $tags));
            $this->assertSame('plain', Cache::get('plain'));
        }
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    #[TestWith([60])]
    #[TestWith([null])]
    public function testRememberPropagatesLoaderFailures(?int $ttl): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $failure = new RuntimeException('Callback failed');
        try {
            Cache::remember('key', $ttl, fn () => throw $failure, tags: ['failed']);
            $this->fail('Expected the loader failure.');
        } catch (RuntimeException $caught) {
            $this->assertSame($failure, $caught);
        }

        $this->assertFalse($this->hasForwardField('failed', 'key'));
        $this->assertTrue(Cache::add('key', 'value', $ttl));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testRememberCachesFalsyValues(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        foreach ([false, '', 0, []] as $index => $value) {
            $key = "key:{$index}";
            $this->assertSame($value, Cache::remember($key, 60, fn () => $value, tags: ['values']));
            $this->assertSame($value === 0 ? '0' : $value, Cache::get($key));
            $this->assertSame($value === 0 ? '0' : $value, Cache::remember($key, 60, fn () => self::fail()));
        }
    }

    public function testNullResultsLeaveKeysAvailableForAdd(): void
    {
        $cache = $this->cache();
        $this->assertNull($cache->remember('temporary', 60, fn () => null));
        $this->assertNull($cache->remember('permanent', null, fn () => null));

        $this->assertTrue($cache->add('temporary', 'value', 60));
        $this->assertTrue($cache->add('permanent', 'value', 60));
    }

    public function testOrdinaryNullLeavesRefreshableKeysAvailableForAdd(): void
    {
        $cache = $this->cache();
        $this->assertNull($cache->staleWhileRevalidate('key', 0, 60, 5, fn () => null));
        $this->assertTrue($cache->add('key', 'plain', 60));

        $this->assertNull($cache->staleWhileRevalidate('key', 0, 60, 5, fn () => null));
        $this->assertNull($cache->get('key'));

        $cache->staleWhileRevalidate('key', 0, 60, 5, fn () => 'stale');
        $this->assertSame('stale', $cache->staleWhileRevalidate('key', 0, 60, 5, fn () => null));
        defer()->invoke();

        $this->assertTrue($cache->add('key', 'refilled', 60));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testCachedNullBlocksAddsUntilItsTagIsInvalidated(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $count = 0;
        $load = static function () use (&$count): null {
            ++$count;

            return null;
        };

        $this->assertNull(Cache::rememberNullable('profile', 60, $load, tags: ['users']));
        $this->assertNull(Cache::get('profile'));
        $this->assertNull(Cache::rememberNullable('profile', 60, $load, tags: ['users']));
        $this->assertNull(Cache::remember('profile', 60, fn () => self::fail()));
        $this->assertFalse(Cache::add('profile', 'new', null));
        $this->assertSame(1, $count);

        Cache::invalidateTags(['users']);
        $this->assertNull(Cache::rememberNullable('profile', 60, $load, tags: ['users']));
        $this->assertSame(2, $count);
    }
}
