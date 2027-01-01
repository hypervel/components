<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use function array_fill_keys;

final class TagConsistencyIntegrationTest extends IndexedRedisCacheTestCase
{
    public function testFullClearRemovesBothTimedAndPermanentEntriesAndTheirIndexes(): void
    {
        $cache = $this->cache();
        $cache->put('plain', 'value', 60);
        $cache->put('single', 'value', 60, tags: ['one']);
        $cache->put('both', 'value', 60, tags: ['one', 'two']);
        $cache->put('permanent', 'value', null, tags: ['three']);
        $keys = ['plain', 'single', 'both', 'permanent'];
        $this->assertSame(array_fill_keys($keys, 'value'), $cache->getMany($keys));
        $this->assertTrue($this->hasForwardField('one', 'single'));

        $cache->flush();
        $this->assertSame(array_fill_keys($keys, null), $cache->getMany($keys));
        foreach ($keys as $key) {
            $bucket = $this->indexBucket($key);
            $this->assertRedisKeyNotExists($bucket . 'r:' . $key);
            $this->assertRedisKeyNotExists($bucket . 'registry');
        }
        $this->assertFalse($this->hasForwardField('one', 'single'));
        $this->assertFalse($this->hasForwardField('two', 'both'));
        $this->assertFalse($this->hasForwardField('three', 'permanent'));
    }

    public function testReplacementPrunesOnlyObsoleteFields(): void
    {
        $cache = $this->cache();
        $cache->put('key', 'first', 60, tags: ['a', 'b']);
        $cache->put('key', 'second', 60, tags: ['a', 'b']);
        $this->assertSame('second', $cache->get('key'));
        $this->assertSame(0, $this->store()->flushStaleTags()['orphans_removed']);

        $cache->put('key', 'third', 60, tags: ['b', 'c']);
        $reverse = $this->indexBucket('key') . 'r:key';
        $this->assertEqualsCanonicalizing(['b', 'c'], $this->redis()->hKeys($reverse));
        $this->assertTrue($this->hasForwardField('a', 'key'));
        $this->assertSame(1, $this->store()->flushStaleTags()['orphans_removed']);
        $this->assertFalse($this->hasForwardField('a', 'key'));
        $this->assertTrue($this->hasForwardField('b', 'key'));
        $this->assertTrue($this->hasForwardField('c', 'key'));
        $this->assertSame('third', $cache->get('key'));

        $cache->put('key', 'fourth', null, tags: ['d', 'e']);
        $this->assertEqualsCanonicalizing(['d', 'e'], $this->redis()->hKeys($reverse));
        $cache->invalidateTags(['b', 'c']);
        $this->assertSame('fourth', $cache->get('key'));
    }

    public function testInvalidationAndForgetManyLeaveReusedKeysAlone(): void
    {
        $cache = $this->cache();
        $cache->putMany(['plain' => 'old', '12' => 'old'], null, tags: ['shared', 'stale']);
        $cache->invalidateTags(['shared']);
        $this->assertNull($cache->get('plain'));
        $this->assertFalse($this->hasForwardField('shared', 'plain'));
        $this->assertTrue($this->hasForwardField('stale', 'plain'));

        $cache->put('plain', 'untagged', 60);
        $cache->put('12', 'replacement', null, tags: ['current']);
        $cache->invalidateTags(['stale']);
        $this->assertSame(['plain' => 'untagged', '12' => 'replacement'], $cache->many(['plain', '12']));

        $cache->put('plain', 'tagged', 60, tags: ['current']);
        $cache->forgetMany(['plain', '12', 'missing']);
        foreach (['plain', '12'] as $key) {
            $this->assertNull($cache->get($key));
            $this->assertRedisKeyNotExists($this->indexBucket($key) . 'r:' . $key);
        }
        $values = ['plain' => 'one', '12' => 'two'];
        $cache->putMany($values, null);
        $cache->invalidateTags(['current']);
        $this->assertSame($values, $cache->getMany(['plain', '12']));
    }

    public function testRepeatedCounterChangesOnlyKeepTheLatestMemberships(): void
    {
        $cache = $this->cache();
        $cache->put('counter', 10, 60, tags: ['initial', 'other']);
        $this->assertSame(15, $cache->increment('counter', 5, tags: ['a']));
        $this->assertSame(12, $cache->increment('counter', -3, tags: ['b', 'c']));
        $this->assertSame(3, $this->store()->flushStaleTags()['orphans_removed']);
        foreach (['initial', 'other', 'a'] as $tag) {
            $this->assertFalse($this->hasForwardField($tag, 'counter'));
        }
        $this->assertTrue($this->hasForwardField('b', 'counter'));
        $this->assertTrue($this->hasForwardField('c', 'counter'));
        $this->assertSame(12, $cache->integer('counter'));
    }
}
