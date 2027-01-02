<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Testbench\Attributes\WithConfig;

use function sleep;
use function usleep;

final class HashLifecycleIntegrationTest extends IndexedRedisCacheTestCase
{
    #[WithConfig('cache.stores.redis.prefix', '{posts}:')]
    public function testMixedDeadlinesExpireOnlyTheirOwnFieldsAndDropEmptyHashes(): void
    {
        $cache = $this->cache();
        $cache->putMany(['short' => 'a', 'second' => 'b'], 1, tags: ['timed', 'all', 'short-only']);
        $cache->put('long', 'c', 2, tags: ['timed', 'all']);
        $cache->put('permanent', 'd', null, tags: ['all', 'permanent']);
        $cache->put('other', 'e', null, tags: ['permanent']);
        $bucket = $this->indexBucket('short');
        $redis = $this->redis();
        $this->assertSame(3, $redis->hlen($bucket . 'f:timed'));
        $this->assertSame(4, $redis->hlen($bucket . 'f:all'));
        $this->assertSame(2, $redis->hlen($bucket . 'f:short-only'));
        $this->assertSame(2, $redis->hlen($bucket . 'f:permanent'));

        usleep(1500000);

        foreach (['short', 'second'] as $key) {
            $this->assertNull($cache->get($key));
            foreach (['timed', 'all', 'short-only'] as $tag) {
                $this->assertFalse($this->hasForwardField($tag, $key));
                $this->assertFalse((bool) $redis->hexists($bucket . 'r:' . $key, $tag));
            }
            $this->assertRedisKeyNotExists($bucket . 'r:' . $key);
        }
        $this->assertRedisKeyNotExists($bucket . 'f:short-only');
        $this->assertSame('c', $cache->get('long'));
        $this->assertTrue($this->hasForwardField('timed', 'long'));
        $this->assertSame(1, $redis->hlen($bucket . 'f:timed'));

        sleep(1);

        $this->assertFalse($this->hasForwardField('timed', 'long'));
        $this->assertFalse($this->hasForwardField('all', 'long'));
        $this->assertRedisKeyNotExists($bucket . 'f:timed');
        $this->assertSame(1, $redis->hlen($bucket . 'f:all'));
        $this->assertSame(2, $redis->hlen($bucket . 'f:permanent'));
        $this->assertTrue($this->hasForwardField('all', 'permanent'));
        $this->assertSame('d', $cache->get('permanent'));
    }

    public function testOrphansRespectTheirOriginalLifetimeUntilPruned(): void
    {
        $cache = $this->cache();
        $cache->put('short', 'value', 1, tags: ['timed']);
        $cache->put('permanent', 'value', null, tags: ['forever']);
        foreach (['short' => 'timed', 'permanent' => 'forever'] as $key => $tag) {
            $bucket = $this->indexBucket($key);
            $this->redis()->del($bucket . 'd:' . $key);
            $this->assertNull($cache->get($key));
            $this->assertTrue($this->hasForwardField($tag, $key));
        }

        usleep(1500000);

        $this->assertFalse($this->hasForwardField('timed', 'short'));
        $this->assertRedisKeyNotExists($this->indexBucket('short') . 'f:timed');
        $this->assertTrue($this->hasForwardField('forever', 'permanent'));
        $this->store()->flushStaleTags();
        $this->assertFalse($this->hasForwardField('forever', 'permanent'));
    }
}
