<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Support\Facades\Cache;

use function array_values;

final class IndexedCacheTest extends IndexedRedisCacheTestCase
{
    public function testTaggedEntriesUseOrdinaryReadsAndDeletes(): void
    {
        $cache = $this->cache();
        $cache->putMany(['first' => 'one', 'second' => 'two'], 60, tags: ['items']);
        $this->assertSame('one', $cache->get('first', 'default'));
        $this->assertTrue($cache->has('first'));
        $this->assertSame(['first' => 'one', 'second' => 'two'], $cache->many(['first', 'second']));
        $this->assertSame('one', $cache->pull('first'));
        $this->assertTrue($cache->missing('first'));
        $cache->forget('second');
        $this->assertNull($cache->get('second'));
        $cache->invalidateTags(['items']);
        $this->assertSame(0, $this->store()->flushStaleTags()['hashes_scanned']);
    }

    public function testElapsedStoreWritesDeleteTheValueAndItsReverseIndex(): void
    {
        $store = $this->store();
        $store->putMany(['first' => 1, 'second' => 2, 'third' => 3], 60, ['items']);

        $this->assertTrue($store->touch('first', 0));
        $this->assertTrue($store->put('second', 4, -1));
        $this->assertTrue($store->putMany(['third' => 5], 0, ['new']));

        foreach (['first', 'second', 'third'] as $key) {
            $this->assertNull($store->get($key));
            $this->assertRedisKeyNotExists($this->indexBucket($key) . 'r:' . $key);
        }
    }

    public function testOldMembershipCannotInvalidateOrPruneAReplacement(): void
    {
        $cache = $this->cache();
        $cache->putMany(['first' => 'a', 'second' => 'b', "binary\0key" => false, "binary\0k" => 'sibling'], 60, tags: ['former', 'shared']);
        $this->assertSame([false, 'sibling'], array_values($cache->getMany(["binary\0key", "binary\0k"])));
        $cache->put('first', 'new', null, tags: ['current']);
        $cache->put('second', 'plain', 60);
        $this->assertFalse($cache->add('first', 'rejected', 60, tags: ['former']));
        $this->assertTrue($cache->touch('first', 120));
        $cache->invalidateTags(['former']);
        $this->assertSame([
            'second' => 'plain', "binary\0key" => null, 'first' => 'new', "binary\0k" => null,
        ], $cache->getMany(['second', "binary\0key", 'first', "binary\0k"]));
        $this->assertGreaterThan(0, $this->store()->flushStaleTags()['orphans_removed']);
        $cache->invalidateTags(['current']);
        $this->assertNull($cache->get('first'));
        $this->assertSame('plain', $cache->get('second'));
    }

    public function testCounterPreservesExactIntegersAndOnlyReplacesTagsWhenRequested(): void
    {
        $cache = $this->cache();
        $this->assertSame(PHP_INT_MIN, $cache->increment('key', PHP_INT_MIN, tags: ['0']));
        $this->assertSame(PHP_INT_MIN + 1, $cache->increment('key'));
        $cache->invalidateTags(['0']);
        $this->assertTrue($cache->add('key', 45, null, tags: ['old']));
        $this->assertSame(42, $cache->increment('key', -3, tags: ['new']));
        $cache->invalidateTags(['old']);
        $this->assertSame(42, $cache->integer('key'));
        $cache->invalidateTags(['new']);
        $this->assertNull($cache->get('key'));
    }

    public function testClearingEitherLayoutPreservesTheOtherAndTheirSharedLock(): void
    {
        $indexed = $this->cache();
        $plain = Cache::build(['driver' => 'redis', 'connection' => 'default', 'prefix' => $this->store()->getPrefix()]);
        $lock = $plain->lock('key', 60);

        $this->assertTrue($lock->acquire());
        $plain->put('key', 'plain', null);
        $indexed->put('key', 'indexed', null, tags: ['tag']);
        $plain->flush();
        $this->assertSame('indexed', $indexed->get('key'));
        $indexed->invalidateTags(['tag']);
        $this->assertNull($indexed->get('key'));
        $plain->put('key', 'plain', null);
        $indexed->put('key', 'indexed', null, tags: ['tag']);
        $indexed->flush();
        $this->assertSame('plain', $plain->get('key'));
        $this->assertNull($indexed->get('key'));
        $this->assertFalse($indexed->lock('key', 60)->acquire());
        $this->assertTrue($lock->release());
    }
}
