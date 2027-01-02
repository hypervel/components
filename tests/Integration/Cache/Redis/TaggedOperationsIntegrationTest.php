<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Cache\StoredValue;
use Hypervel\Testbench\Attributes\WithConfig;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function array_fill_keys;
use function array_keys;

final class TaggedOperationsIntegrationTest extends IndexedRedisCacheTestCase
{
    public function testCountersPreserveLargeIntegersAndTheExactDeadline(): void
    {
        $cache = $this->cache();
        $redis = $this->redis();
        $large = 9007199254740993;
        $this->assertSame($large, $cache->increment('votes', $large, tags: ['counts']));
        $this->assertSame(-$large, $cache->increment('debt', -$large, tags: ['counts']));
        $this->assertSame((string) -$large, $cache->get('debt'));

        $this->assertTrue($cache->touch('votes', 60));
        $bucket = $this->indexBucket('votes');
        $expiresAt = $redis->pexpiretime($bucket . 'd:votes');
        $this->assertSame($large - 1, $cache->increment('votes', -1, tags: ['counts']));
        $this->assertSame($large, $cache->increment('votes'));
        $this->assertSame($expiresAt, $redis->pexpiretime($bucket . 'd:votes'));
        $this->assertSame([$expiresAt], $redis->hpexpiretime($bucket . 'r:votes', ['counts']));
        $this->assertSame([$expiresAt], $redis->hpexpiretime($bucket . 'f:counts', ['votes']));
    }

    #[TestWith(['01', 1])]
    #[TestWith(['not-an-integer', -1])]
    #[TestWith([PHP_INT_MIN, -1])]
    #[TestWith([PHP_INT_MAX, 1])]
    public function testRejectedCountersPreserveValueAndTags(string|int $value, int $amount): void
    {
        $cache = $this->cache();
        $cache->put('count', $value, 60, tags: ['old']);
        try {
            $cache->increment('count', $amount, tags: ['new']);
            $this->fail('Expected the counter update to fail.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('rejected increment()', $failure->getMessage());
        }

        $this->assertSame((string) $value, $cache->get('count'));
        $this->assertFalse($this->hasForwardField('new', 'count'));
        $this->assertTrue($this->hasForwardField('old', 'count'));
        $this->assertSame(['old'], $this->redis()->hKeys($this->indexBucket('count') . 'r:count'));
    }

    public function testCreationDiscardsEvictedEntriesMemberships(): void
    {
        $cache = $this->cache();
        $cache->putMany(['item' => 'old', 'counter' => 40], 60, tags: ['old']);
        $bucket = $this->indexBucket('item');
        $this->redis()->del($bucket . 'd:item');
        $this->redis()->del($this->indexBucket('counter') . 'd:counter');
        $this->assertTrue($cache->add('item', 'replacement', null, tags: ['new']));
        $this->assertSame(['new'], $this->redis()->hKeys($bucket . 'r:item'));
        $this->assertSame([-1], $this->redis()->hpexpiretime($bucket . 'r:item', ['new']));
        $this->assertSame(1, $cache->increment('counter'));
        $cache->invalidateTags(['old']);
        $this->assertSame('replacement', $cache->get('item'));
        $this->assertSame(1, $cache->integer('counter'));
    }

    public function testWritesSupportMoreTagsThanLuaCanUnpackAtOnce(): void
    {
        $tags = [];
        for ($index = 1; $index <= 8001; ++$index) {
            $tags[] = "bulk-tag:{$index}";
        }

        $cache = $this->cache();
        $this->assertTrue($cache->tryPutMany(['many' => 'many-value'], 60, tags: $tags));
        $this->assertTrue($cache->tryPut('put', 'put-value', 60, tags: $tags));
        $this->assertTrue($cache->add('add', 'add-value', 60, tags: $tags));
        $this->assertTrue($cache->tryPut('forever', 'forever-value', null, tags: $tags));
        $this->assertSame(1, $cache->increment('counter', tags: $tags));

        $keys = ['many', 'put', 'add', 'forever', 'counter'];
        foreach ($keys as $key) {
            $this->assertSame(8001, $this->redis()->hLen($this->indexBucket($key) . 'r:' . $key));
        }

        $this->assertSame('put-value', $cache->get('put'));
        $this->assertTrue($cache->touch('put', 120));
        $cache->invalidateTags([$tags[8000]]);
        $this->assertSame(array_fill_keys($keys, null), $cache->getMany($keys));
    }

    #[TestWith([3600])]
    #[TestWith([null])]
    public function testFailedAddPreservesTheExistingTagExpiry(?int $seconds): void
    {
        $cache = $this->cache();
        $cache->put('key', 'original', $seconds, tags: ['posts']);
        $bucket = $this->indexBucket('key');
        $deadline = $this->redis()->pexpiretime($bucket . 'd:key');
        $this->assertFalse($cache->add('key', 'replacement', 1, tags: ['posts']));
        $this->assertSame([$deadline], $this->redis()->hpexpiretime($bucket . 'f:posts', ['key']));
        $this->assertSame([$deadline], $this->redis()->hpexpiretime($bucket . 'r:key', ['posts']));
        $this->assertSame($deadline, $this->redis()->pexpiretime($bucket . 'd:key'));
        $this->assertSame(0, $this->store()->flushStaleTags()['orphans_removed']);
        $cache->invalidateTags(['posts']);
        $this->assertNull($cache->get('key'));
    }

    public function testReusingOrphanedFieldsAndAddingOverCachedNull(): void
    {
        $cache = $this->cache();
        $cache->rememberNullable('key', 60, fn () => null, tags: ['posts']);
        $this->assertFalse($cache->add('key', 'replacement', null, tags: ['other']));
        $this->assertSame(StoredValue::NULL_SENTINEL, $this->store()->get('key'));
        $cache->forget('key');
        $this->assertTrue($this->hasForwardField('posts', 'key'));
        $this->assertTrue($cache->add('key', 'replacement', 120, tags: ['posts']));
        $this->assertSame('replacement', $cache->get('key'));
        $cache->invalidateTags(['posts']);
        $this->assertNull($cache->get('key'));
    }

    #[WithConfig('cache.stores.redis.prefix', '{batch}:')]
    public function testLargeBatchIndexesEachEntryAndReadsDefaultsInOrder(): void
    {
        $values = [];
        for ($index = 0; $index < 1500; ++$index) {
            $values["large_key_{$index}"] = "value_{$index}";
        }

        $cache = $this->cache();
        $this->assertTrue($cache->tryPutMany($values, 60, tags: ['large', 'shared']));
        $this->assertSame($values, $cache->getMany(array_keys($values)));
        $this->assertSame([
            'large_key_0' => 'value_0',
            'missing' => 'fallback',
            'large_key_1499' => 'value_1499',
        ], $cache->many(['large_key_0', 'missing' => 'fallback', 'large_key_1499']));

        $bucket = $this->indexBucket('large_key_0');
        $this->assertSame(1500, $this->redis()->hLen($bucket . 'f:large'));
        foreach (['large_key_0', 'large_key_256', 'large_key_1499'] as $key) {
            $this->assertTrue($this->hasForwardField('large', $key));
            $this->assertEqualsCanonicalizing(['large', 'shared'], $this->redis()->hKeys($bucket . 'r:' . $key));
        }

        $cache->invalidateTags(['shared']);
        $this->assertSame(array_fill_keys(array_keys($values), null), $cache->getMany(array_keys($values)));
    }
}
