<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use DateInterval;
use Hypervel\Cache\StoredValue;
use Hypervel\Support\CarbonImmutable;

use function is_int;
use function unserialize;

final class TtlHandlingIntegrationTest extends IndexedRedisCacheTestCase
{
    public function testLifetimesAndReplacementApplyToTheEntryAndBothIndexes(): void
    {
        $this->freezeTime();
        $cache = $this->cache();
        $bucket = $this->indexBucket('key');
        $redis = $this->redis();
        $year = 365 * 24 * 60 * 60;
        foreach ([$year, 60, CarbonImmutable::now()->addSeconds(60), new DateInterval('PT60S'), 30, null] as $index => $ttl) {
            $cache->put('key', "value:{$index}", $ttl, tags: ['items']);
            $this->assertSame("value:{$index}", $cache->get('key'));
            $seconds = $ttl === null ? -1 : (is_int($ttl) ? $ttl : 60);
            $remaining = $redis->ttl($bucket . 'd:key');
            $this->assertLessThanOrEqual($seconds, $remaining);
            $this->assertGreaterThanOrEqual($seconds > 0 ? $seconds - 5 : -1, $remaining);
            $deadline = $redis->pexpiretime($bucket . 'd:key');
            $this->assertSame([$deadline], $redis->hpexpiretime($bucket . 'f:items', ['key']));
            $this->assertSame([$deadline], $redis->hpexpiretime($bucket . 'r:key', ['items']));
        }
    }

    public function testTouchCanShortenAMembershipAndKeepCachedNullThroughPruning(): void
    {
        $cache = $this->cache();
        $this->assertNull($cache->rememberNullable('key', 1, fn () => null, tags: ['nullable']));
        $this->assertTrue($cache->touch('key', 120));
        $bucket = $this->indexBucket('key');
        $redis = $this->redis();
        $long = $redis->pexpiretime($bucket . 'd:key');
        $this->assertSame([$long], $redis->hpexpiretime($bucket . 'f:nullable', ['key']));
        $this->assertGreaterThan(100, $redis->ttl($bucket . 'd:key'));
        $this->assertTrue($cache->touch('key', 30));
        $short = $redis->pexpiretime($bucket . 'd:key');
        $this->assertLessThan($long, $short);
        $this->assertSame([$short], $redis->hpexpiretime($bucket . 'f:nullable', ['key']));
        $this->assertSame([$short], $redis->hpexpiretime($bucket . 'r:key', ['nullable']));
        $this->assertGreaterThan(20, $redis->ttl($bucket . 'd:key'));
        $this->assertLessThanOrEqual(30, $redis->ttl($bucket . 'd:key'));

        $this->assertSame(0, $this->store()->flushStaleTags()['orphans_removed']);
        $this->assertNull($cache->rememberNullable('key', 60, fn () => self::fail()));
        $this->assertSame(StoredValue::NULL_SENTINEL, unserialize($redis->get($bucket . 'd:key')));
        $cache->invalidateTags(['nullable']);
        $this->assertNull($this->store()->get('key'));
    }

    public function testTouchDoesNotIndexMissingOrUntaggedEntries(): void
    {
        $cache = $this->cache();
        $bucket = $this->indexBucket('plain');
        $this->assertFalse($cache->touch('plain', 60));
        $this->assertRedisKeyNotExists($bucket . 'r:plain');
        $cache->put('plain', 'value', 60);
        $this->assertSame('value', $cache->get('plain'));
        $this->assertGreaterThan(50, $this->redis()->ttl($bucket . 'd:plain'));
        $this->assertLessThanOrEqual(60, $this->redis()->ttl($bucket . 'd:plain'));
        $this->assertTrue($cache->touch('plain', 120));
        $this->assertGreaterThan(100, $this->redis()->ttl($bucket . 'd:plain'));
        $this->assertRedisKeyNotExists($bucket . 'r:plain');
        $cache->put('plain', 'permanent', null);
        $this->assertSame(-1, $this->redis()->ttl($bucket . 'd:plain'));
        $this->assertRedisKeyNotExists($bucket . 'registry');
    }
}
