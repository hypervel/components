<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use function array_fill;
use function count;

final class HashExpirationIntegrationTest extends IndexedRedisCacheTestCase
{
    public function testWritesAndTouchSetTheSameDeadlineInBothDirections(): void
    {
        $cache = $this->cache();
        $tags = ['posts', 'user:1', '0'];
        $this->assertTrue($cache->add('item', 'initial', 10, tags: $tags));
        $first = $this->assertDeadlines('item', $tags);
        $this->assertGreaterThan(0, $first);
        $this->assertLessThanOrEqual(10000, $this->redis()->pttl($this->indexBucket('item') . 'd:item'));

        $cache->put('item', 'replacement', 60, tags: $tags);
        $updated = $this->assertDeadlines('item', $tags);
        $this->assertGreaterThanOrEqual($first + 50000, $updated);

        $this->assertTrue($cache->touch('item', 120));
        $this->assertGreaterThanOrEqual($updated + 60000, $this->assertDeadlines('item', $tags));

        $cache->put('item', 'permanent', null, tags: $tags);
        $this->assertSame(-1, $this->assertDeadlines('item', $tags));
    }

    public function testSignedIncrementsKeepTheDeadlineAcrossRetagging(): void
    {
        $cache = $this->cache();
        $cache->put('views', 10, 60, tags: ['counters']);
        $deadline = $this->assertDeadlines('views', ['counters']);

        $this->assertSame(11, $cache->increment('views'));
        $this->assertSame($deadline, $this->assertDeadlines('views', ['counters']));
        $this->assertSame(-14, $cache->increment('views', -25, tags: ['daily']));
        $this->assertSame($deadline, $this->assertDeadlines('views', ['daily']));
        $cache->invalidateTags(['counters']);
        $this->assertSame(-14, $cache->integer('views'));
    }

    /** @param list<string> $tags */
    private function assertDeadlines(string $key, array $tags): int
    {
        $bucket = $this->indexBucket($key);
        $redis = $this->redis();
        $deadline = $redis->pexpiretime($bucket . 'd:' . $key);
        $this->assertIsInt($deadline);
        $this->assertGreaterThanOrEqual(-1, $deadline);
        $this->assertSame(-1, $redis->ttl($bucket . 'r:' . $key));
        $this->assertSame(array_fill(0, count($tags), $deadline), $redis->hpexpiretime($bucket . 'r:' . $key, $tags));
        foreach ($tags as $tag) {
            $this->assertSame(-1, $redis->ttl($bucket . 'f:' . $tag));
            $this->assertSame([$deadline], $redis->hpexpiretime($bucket . 'f:' . $tag, [$key]));
        }

        return $deadline;
    }
}
