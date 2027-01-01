<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Testbench\Attributes\WithConfig;

final class PruneIntegrationTest extends IndexedRedisCacheTestCase
{
    #[WithConfig('cache.default', 'file')]
    #[WithConfig('database.redis.options.prefix', 'scan-prefix:')]
    #[WithConfig('database.redis.options.scan_prefix', true)]
    public function testManualPruneFindsNamedIndexesAndPreservesLiveMembersAcrossBuckets(): void
    {
        $first = '{orphan-a}:post';
        $second = '{orphan-b}:post';
        $cache = $this->cache();
        $cache->putMany([$first => 'one', $second => 'two'], 60, tags: ['posts', 'shared']);
        $cache->put('live', 'current', 60, tags: ['shared']);
        $cache->invalidateTags(['posts']);

        $this->assertRedisKeysUseDifferentClusterSlots(
            $this->indexBucket($first) . 'f:shared',
            $this->indexBucket($second) . 'f:shared',
        );
        foreach ([$first, $second] as $key) {
            $this->assertNull($cache->get($key));
            $this->assertTrue($this->hasForwardField('shared', $key));
        }

        $this->artisan('cache:prune-stale-tags')
            ->assertOutputContains('Stale cache tags pruned from [redis].')
            ->assertSuccessful();

        foreach ([$first, $second] as $key) {
            $this->assertFalse($this->hasForwardField('shared', $key));
        }
        $this->assertTrue($this->hasForwardField('shared', 'live'));
        $this->assertSame('current', $cache->get('live'));
        $cache->invalidateTags(['shared']);
        $this->assertNull($cache->get('live'));
    }

    public function testForgetDetachesTheEntryImmediatelyAndPruneReclaimsPermanentFields(): void
    {
        $cache = $this->cache();
        $cache->put('post', 'old', null, tags: ['posts', 'user:1']);
        $cache->forget('post');
        $bucket = $this->indexBucket('post');
        $this->assertNull($cache->get('post'));
        $this->assertRedisKeyNotExists($bucket . 'r:post');
        $this->assertTrue($this->hasForwardField('posts', 'post'));

        $cache->put('post', 'replacement', null, tags: ['new']);
        $cache->invalidateTags(['posts']);
        $this->assertSame('replacement', $cache->get('post'));
        $this->assertTrue($this->redis()->sismember($bucket . 'registry', 'user:1'));

        $result = $this->store()->flushStaleTags();
        $this->assertSame(1, $result['orphans_removed']);
        $this->assertSame(1, $result['orphaned_tags_removed']);
        $this->assertRedisKeyNotExists($bucket . 'f:user:1');
        $this->assertFalse($this->redis()->sismember($bucket . 'registry', 'user:1'));
        $cache->invalidateTags(['new']);
        $this->assertNull($cache->get('post'));
    }

    public function testPruneRemovesBothDirectionsAfterValueEviction(): void
    {
        $this->cache()->put('post', 'value', 60, tags: ['posts']);
        $bucket = $this->indexBucket('post');
        $this->redis()->del($bucket . 'd:post');
        $this->assertRedisKeyExists($bucket . 'r:post');
        $this->assertTrue($this->hasForwardField('posts', 'post'));

        $this->store()->flushStaleTags();

        $this->assertRedisKeyNotExists($bucket . 'f:posts');
        $this->assertRedisKeyNotExists($bucket . 'r:post');
        $this->assertRedisKeyNotExists($bucket . 'registry');
    }

    public function testPruneTraversesLargeRegistriesAndDeduplicatesNestedTargets(): void
    {
        config([
            'cache.stores.inner' => ['driver' => 'stack', 'stores' => ['file', 'redis']],
            'cache.stores.outer' => ['driver' => 'stack', 'stores' => ['inner', 'redis']],
        ]);
        $cache = $this->cache();
        for ($index = 1; $index <= 300; ++$index) {
            $cache->put("post:{$index}", $index, null, tags: ['posts', "user:{$index}"]);
        }
        $cache->invalidateTags(['posts']);
        foreach ([1, 25, 50, 300] as $index) {
            $this->assertTrue($this->hasForwardField("user:{$index}", "post:{$index}"));
        }

        $this->artisan('cache:prune-stale-tags outer redis')
            ->assertOutputContains('Stale cache tags pruned from [redis].')
            ->assertSuccessful();

        for ($index = 1; $index <= 300; ++$index) {
            $this->assertFalse($this->hasForwardField("user:{$index}", "post:{$index}"));
        }
    }

    public function testInvalidationDeregistersEveryEmptiedTag(): void
    {
        $this->cache()->put('key', 'value', 60, tags: ['first', 'second']);
        $registry = $this->indexBucket('key') . 'registry';
        $this->assertTrue($this->redis()->sismember($registry, 'first'));
        $this->assertTrue($this->redis()->sismember($registry, 'second'));
        $this->cache()->invalidateTags(['first', 'second']);
        $this->assertRedisKeyNotExists($registry);
    }
}
