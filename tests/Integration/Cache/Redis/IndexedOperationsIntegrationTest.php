<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use function array_fill_keys;
use function array_map;
use function array_values;
use function range;

final class IndexedOperationsIntegrationTest extends IndexedRedisCacheTestCase
{
    public function testConditionalAddsAndCountersRespectReplacedMemberships(): void
    {
        $cache = $this->cache();
        $this->assertTrue($cache->add('votes', 10, 60, tags: ['old']));
        $this->assertFalse($cache->add('votes', 55, 60, tags: ['rejected']));
        $cache->invalidateTags(['rejected']);
        $this->assertSame(10, $cache->integer('votes'));
        $this->assertSame(11, $cache->increment('votes', tags: ['new']));
        $cache->invalidateTags(['old']);
        $this->assertSame(16, $cache->increment('votes', 5));
        $this->assertSame(15, $cache->increment('votes', -1));
        $this->assertSame(12, $cache->increment('votes', -3));
        $this->assertSame(12, $cache->integer('votes'));
        $cache->invalidateTags(['new']);
        $this->assertNull($cache->get('votes'));
    }

    public function testBatchAndOverlappingTagsInvalidateOnlyTheCurrentEntries(): void
    {
        $cache = $this->cache();
        $cache->putMany(['first' => 'a', 'second' => 'b', 'third' => 'c'], 60, tags: ['shared', 'original']);
        $cache->put('third', 'updated', 60, tags: ['shared', 'replacement']);
        $cache->put('unrelated', 'retained', 60, tags: ['other']);

        $this->assertSame(['a', 'b', 'updated'], array_values($cache->getMany(['first', 'second', 'third'])));
        $cache->invalidateTags(['original']);
        $this->assertSame([null, null, 'updated'], array_values($cache->getMany(['first', 'second', 'third'])));
        $cache->put('first', 'new', 60, tags: ['first']);
        $cache->invalidateTags(['first', 'shared']);
        $this->assertNull($cache->get('first'));
        $this->assertNull($cache->get('third'));
        $this->assertSame('retained', $cache->get('unrelated'));
    }

    public function testMixedWritesAndRememberHitsShareOneKeySpace(): void
    {
        $cache = $this->cache();
        $cache->put('timed', 'value', 60, tags: ['mixed']);
        $cache->put('permanent', 'persistent', null, tags: ['mixed']);
        $this->assertTrue($cache->add('counter', 0, 60, tags: ['mixed']));
        $this->assertSame(10, $cache->increment('counter', 10));
        $this->assertSame(7, $cache->increment('counter', -3));
        $this->assertSame('computed', $cache->remember('miss', 60, fn () => 'computed', tags: ['mixed']));
        $this->assertSame('forever', $cache->remember('forever', null, fn () => 'forever', tags: ['mixed']));
        $this->assertSame('computed', $cache->remember('miss', 60, fn () => self::fail(), tags: ['other']));
        $keys = ['timed', 'permanent', 'counter', 'miss', 'forever'];
        $this->assertSame('value', $cache->get('timed'));
        $this->assertSame('persistent', $cache->get('permanent'));
        $this->assertSame('forever', $cache->get('forever'));
        $this->assertSame(7, $cache->integer('counter'));

        $cache->invalidateTags(['mixed']);
        $this->assertSame(array_fill_keys($keys, null), $cache->getMany($keys));
    }

    public function testNumericKeysRetainTheirIdentityAfterReassignment(): void
    {
        $cache = $this->cache();
        $cache->putMany(['0' => 'first', '01' => 'second'], 60, tags: ['old', 'shared']);
        $cache->invalidateTags(['shared']);
        $cache->put('0', 'replacement', 60, tags: ['current']);
        $cache->put('01', 'renewed', 60, tags: ['old']);
        $this->assertSame('renewed', $cache->get('01'));
        $cache->invalidateTags(['old']);
        $this->assertSame('replacement', $cache->get('0'));
        $this->assertNull($cache->get('01'));
    }

    public function testTagsAcrossScriptChunksCanEachInvalidateTheEntry(): void
    {
        $cache = $this->cache();
        $tags = array_map(static fn (int $number): string => "tag-{$number}", range(1, 300));
        $cache->put('many', 'value', 60, tags: $tags);
        $this->assertSame('value', $cache->get('many'));
        $this->assertTrue($cache->touch('many', 120));
        $cache->invalidateTags(['tag-299']);
        $this->assertNull($cache->get('many'));
    }
}
