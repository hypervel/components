<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Testbench\Attributes\WithConfig;
use Redis;

use function array_keys;
use function sort;

final class KeyNamingIntegrationTest extends IndexedRedisCacheTestCase
{
    public function testDataAndBothIndexDirectionsHaveDistinctKeys(): void
    {
        $tags = ['registry', 'user:123', 'role:admin'];
        $this->cache()->put('registry', 'value', 60, tags: $tags);
        $bucket = $this->indexBucket('registry');
        $redis = $this->redis();
        $this->assertSame(Redis::REDIS_STRING, $redis->type($bucket . 'd:registry'));
        $this->assertSame(Redis::REDIS_SET, $redis->type($bucket . 'registry'));
        $this->assertSame(Redis::REDIS_HASH, $redis->type($bucket . 'r:registry'));
        $this->assertEqualsCanonicalizing($tags, $redis->hKeys($bucket . 'r:registry'));
        $this->assertEqualsCanonicalizing($tags, $redis->sMembers($bucket . 'registry'));
        foreach ($tags as $tag) {
            $this->assertSame(Redis::REDIS_HASH, $redis->type($bucket . 'f:' . $tag));
            $this->assertSame(['registry'], $redis->hKeys($bucket . 'f:' . $tag));
        }

        $this->cache()->invalidateTags($tags);
        $this->assertRedisKeyNotExists($bucket . 'd:registry');
        $this->assertRedisKeyNotExists($bucket . 'r:registry');
        $this->assertRedisKeyNotExists($bucket . 'registry');
        foreach ($tags as $tag) {
            $this->assertRedisKeyNotExists($bucket . 'f:' . $tag);
        }
    }

    #[WithConfig('cache.stores.redis.prefix', '{app}:')]
    public function testNamesResemblingMetadataCannotCollideInTheSameBucket(): void
    {
        $cache = $this->cache();
        $names = ['posts', 'posts:entries', 'entries', 'f:posts', 'r:posts', 'd:posts', 'registry', '_tagged:f:posts'];
        foreach ($names as $name) {
            $cache->put($name, $name, null, tags: [$name]);
        }
        foreach ($names as $name) {
            $this->assertSame($name, $cache->get($name));
            $cache->invalidateTags([$name]);
            $this->assertNull($cache->get($name));
        }
    }

    public function testClusterPlacementIgnoresHashTagsInLogicalKeys(): void
    {
        if (! $this->usingRedisCluster()) {
            $this->markTestSkipped('Requires Redis Cluster slots.');
        }

        $values = [];
        for ($index = 0; $index < 100; ++$index) {
            $values['{customer}:' . $index] = 'value';
        }
        $this->cache()->putMany($values, null, tags: ['all']);
        $redis = $this->redisClientWithoutPrefix();
        $prefix = $this->redis()->keyPrefix() . $this->getCachePrefix();
        $slots = [];
        foreach ($redis->keys($prefix . '_tagged:*:f:all') as $key) {
            $slots[] = $redis->executeRaw(['CLUSTER', 'KEYSLOT', $key]);
        }
        sort($slots);
        $this->assertSame([682, 2048, 3413, 4778, 6144, 7509, 8874, 10240, 11605, 12970, 14336, 15701], $slots);
        $this->assertSame($values, $this->cache()->getMany(array_keys($values)));
    }
}
