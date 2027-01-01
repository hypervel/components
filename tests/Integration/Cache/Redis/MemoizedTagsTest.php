<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use BadMethodCallException;
use Hypervel\Cache\Events\CacheEvent;
use Hypervel\Cache\Events\CacheFlushed;
use Hypervel\Cache\Events\CacheFlushing;
use Hypervel\Cache\Events\CacheHit;
use Hypervel\Cache\Events\CacheMissed;
use Hypervel\Cache\Events\RetrievingKey;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\Event;

use function array_map;

final class MemoizedTagsTest extends IndexedRedisCacheTestCase
{
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $config = $app->make('config');
        $config->set('cache.stores.redis.prefix', 'first:');
        $config->set('cache.stores.other', ['prefix' => 'second:'] + $config->array('cache.stores.redis'));
    }

    public function testItCanMemoizeWithTagsWhenRetrievingSingleValue(): void
    {
        Cache::put('name', 'Tim', 60, tags: ['foo', 'bar']);

        $live = Cache::get('name');
        $memoized = Cache::memo()->get('name');
        $this->assertSame('Tim', $live);
        $this->assertSame('Tim', $memoized);

        Cache::put('name', 'Taylor', 60, tags: ['foo', 'bar']);

        $live = Cache::get('name');
        $memoized = Cache::memo()->get('name');
        $this->assertSame('Taylor', $live);
        $this->assertSame('Tim', $memoized);
    }

    public function testItCanMemoizeWithTagsWhenRetrievingMultipleValues(): void
    {
        Cache::put('name.0', 'Tim', 60, tags: ['foo', 'bar']);
        Cache::put('name.1', 'Taylor', 60, tags: ['foo', 'bar']);

        $live = Cache::getMany(['name.0', 'name.1']);
        $memoized = Cache::memo()->getMany(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $memoized);

        Cache::put('name.0', 'MacDonald', 60, tags: ['foo', 'bar']);
        Cache::put('name.1', 'Otwell', 60, tags: ['foo', 'bar']);

        $live = Cache::getMany(['name.0', 'name.1']);
        $memoized = Cache::memo()->getMany(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'MacDonald', 'name.1' => 'Otwell'], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $memoized);
    }

    public function testItCanFlushMemoizedValuesWithTags(): void
    {
        Cache::put('name.0', 'Tim', 60, tags: ['foo', 'bar']);
        Cache::put('name.1', 'Taylor', 60, tags: ['foo', 'bar']);

        $live = Cache::getMany(['name.0', 'name.1']);
        $memoized = Cache::memo()->getMany(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $memoized);

        Cache::invalidateTags(['foo', 'bar']);

        $live = Cache::getMany(['name.0', 'name.1']);
        $memoized = Cache::memo()->getMany(['name.0', 'name.1']);
        $this->assertSame(['name.0' => null, 'name.1' => null], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $memoized);

        Cache::memo()->invalidateTags(['foo', 'bar']);
        $memoized = Cache::memo()->getMany(['name.0', 'name.1']);
        $this->assertSame(['name.0' => null, 'name.1' => null], $memoized);
    }

    public function testFlushingTagsForgetsValuesMemoizedByOverlappingTagSets(): void
    {
        Cache::put('first', 'Tim', 60, tags: ['foo']);
        Cache::put('second', 'Taylor', 60, tags: ['foo', 'bar']);

        $memo = Cache::memo();
        $this->assertSame('Tim', $memo->get('first'));
        $this->assertSame('Taylor', $memo->get('second'));
        $memo->invalidateTags(['foo']);
        $this->assertNull($memo->get('first'));
        $this->assertNull($memo->get('second'));
    }

    public function testItCanForgetMemoizedValuesWithTags(): void
    {
        Cache::put('name', 'Tim', 60, tags: ['foo', 'bar']);

        $live = Cache::get('name');
        $memoized = Cache::memo()->get('name');
        $this->assertSame('Tim', $live);
        $this->assertSame('Tim', $memoized);

        Cache::memo()->forget('name');

        $live = Cache::get('name');
        $memoized = Cache::memo()->get('name');
        $this->assertNull($live);
        $this->assertNull($memoized);
    }

    public function testItCanForgetMultipleMemoizedValuesWithTags(): void
    {
        Cache::put('name.0', 'Tim', 60, tags: ['foo', 'bar']);
        Cache::put('name.1', 'Taylor', 60, tags: ['foo', 'bar']);

        $memoized = Cache::memo()->get(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $memoized);

        Cache::memo()->forgetMany(['name.0', 'name.1']);

        $live = Cache::get(['name.0', 'name.1']);
        $memoized = Cache::memo()->get(['name.0', 'name.1']);
        $this->assertSame(['name.0' => null, 'name.1' => null], $live);
        $this->assertSame(['name.0' => null, 'name.1' => null], $memoized);
    }

    public function testItCanIncrementAndDecrementMemoizedValuesWithTags(): void
    {
        Cache::put('count', 1, 60, tags: ['foo', 'bar']);

        $live = Cache::get('count');
        $memoized = Cache::memo()->get('count');
        $this->assertSame('1', $live);
        $this->assertSame('1', $memoized);

        Cache::memo()->increment('count', tags: ['foo', 'bar']);

        $live = Cache::get('count');
        $memoized = Cache::memo()->get('count');
        $this->assertSame('2', $live);
        $this->assertSame('2', $memoized);

        Cache::memo()->increment('count', -1, tags: ['foo', 'bar']);

        $live = Cache::get('count');
        $memoized = Cache::memo()->get('count');
        $this->assertSame('1', $live);
        $this->assertSame('1', $memoized);
    }

    public function testPutManyForTaggedMemoDriver(): void
    {
        Cache::memo()->putMany(['name.0' => 'Tim', 'name.1' => 'Taylor'], 60, tags: ['foo', 'bar']);

        $live = Cache::getMany(['name.0', 'name.1']);
        $memoized = Cache::memo()->get(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $memoized);

        Cache::memo()->putMany(['name.0' => 'MacDonald', 'name.1' => 'Otwell'], 60, tags: ['foo', 'bar']);

        $live = Cache::getMany(['name.0', 'name.1']);
        $memoized = Cache::memo()->getMany(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'MacDonald', 'name.1' => 'Otwell'], $live);
        $this->assertSame(['name.0' => 'MacDonald', 'name.1' => 'Otwell'], $memoized);
    }

    public function testPutForgetsMemoizedValue(): void
    {
        Cache::put('name', 'Tim', 60, tags: ['foo']);
        Cache::memo()->get('name');

        Cache::memo()->put('name', 'Taylor', 60, tags: ['foo']);

        $this->assertSame('Taylor', Cache::memo()->get('name'));
    }

    public function testConfiguredPrefixesKeepTaggedMemoizedValuesSeparate(): void
    {
        $first = Cache::memo();
        $second = Cache::memo('other');
        $this->assertSame('first:', Cache::getStore()->getPrefix());
        $this->assertSame('first:', $first->getStore()->getPrefix());

        $first->put('name', 'Tim', 60, tags: ['foo', 'bar']);
        $second->put('name', 'Taylor', 60, tags: ['foo', 'bar']);
        $this->assertSame('Tim', $first->get('name'));
        $this->assertSame('Taylor', $second->get('name'));

        $first->invalidateTags(['foo']);
        $this->assertNull($first->get('name'));
        $this->assertSame('Taylor', Cache::store('other')->get('name'));
    }

    public function testErrorThrownWhenTagsNotSupported(): void
    {
        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('This cache store does not support tags.');

        Cache::memo('file')->put('name', 'Tim', 60, tags: ['foo', 'bar']);
    }

    public function testNewTagsReplaceTheExistingDependenciesForTheKey(): void
    {
        Cache::put('name', 'Foo', 60, tags: ['foo']);
        Cache::put('name', 'Bar', 60, tags: ['bar']);

        Cache::memo()->invalidateTags(['foo']);
        $this->assertSame('Bar', Cache::memo()->get('name'));
        Cache::memo()->invalidateTags(['bar']);
        $this->assertNull(Cache::memo()->get('name'));
    }

    public function testItFlushesTaggedMemoizedValuesWhenTheStoreIsFlushed(): void
    {
        Cache::put('name', 'Foo', 60, tags: ['foo']);
        Cache::memo()->get('name');

        Cache::memo()->flush();

        $this->assertNull(Cache::memo()->get('name'));
    }

    public function testItResolvesDefaultsWhenRetrievingMultipleTaggedValues(): void
    {
        $this->assertSame(
            ['missing' => 'fallback'],
            Cache::memo()->getMany(['missing'], fn (): string => 'fallback'),
        );

        $this->assertSame(
            ['missing' => null],
            Cache::memo()->get(['missing']),
        );
    }

    public function testItUsesCorrectKeysWhenRetrievingMultipleValuesWithNumericKeys(): void
    {
        Cache::put('10', 'Taylor', 60, tags: ['foo']);
        Cache::put('20', 'Tim', 60, tags: ['foo']);

        $this->assertSame([10 => 'Taylor', 20 => 'Tim'], Cache::memo()->many([10, 20]));
        // Ensure correct keys on the second memoized retrieval.
        $this->assertSame([10 => 'Taylor', 20 => 'Tim'], Cache::memo()->many([10, 20]));
    }

    public function testItUsesCorrectKeysWhenRetrievingPartiallyMemoizedValuesWithNumericKeys(): void
    {
        Cache::put('10', 'Taylor', 60, tags: ['foo']);
        Cache::put('20', 'Tim', 60, tags: ['foo']);

        $this->assertSame('Taylor', Cache::memo()->get('10'));

        $this->assertSame([10 => 'Taylor', 20 => 'Tim'], Cache::memo()->many([10, 20]));
    }

    public function testItDoesNotMemoizeDefaultValues(): void
    {
        $cache = Cache::memo();

        $this->assertSame('first', $cache->get('missing', 'first'));
        $this->assertSame('second', $cache->get('missing', 'second'));
    }

    public function testNullableRememberMemoizesCachedNullWithTags(): void
    {
        $invocations = 0;
        $callback = function () use (&$invocations): null {
            ++$invocations;

            return null;
        };

        $this->assertNull(Cache::memo()->rememberNullable('name', 60, $callback, tags: ['foo']));
        $this->assertNull(Cache::memo()->rememberNullable('name', 60, $callback, tags: ['foo']));

        Cache::forget('name');

        $this->assertNull(Cache::memo()->rememberNullable('name', 60, $callback, tags: ['foo']));
        $this->assertSame(1, $invocations);
    }

    public function testItSupportsEnumKeys(): void
    {
        Cache::put(MemoizedTagsTestKey::Name, 'Tim', 60, tags: ['foo']);

        $this->assertSame('Tim', Cache::memo()->get(MemoizedTagsTestKey::Name));
    }

    public function testMutationsForgetMemoizedValues(): void
    {
        Cache::put('name', 'Tim', 60, tags: ['foo']);
        Cache::memo()->get('name');

        Cache::memo()->put('name', 'Taylor', ttl: null, tags: ['foo']);
        $this->assertSame('Taylor', Cache::memo()->get('name'));

        Cache::put('name', 'Abigail', 60, tags: ['foo']);
        Cache::memo()->touch('name', 60);
        $this->assertSame('Abigail', Cache::memo()->get('name'));

        Cache::put('name', 'Nuno', 60, tags: ['foo']);
        Cache::memo()->get('name');
        Cache::put('name', 'Jess', 60, tags: ['foo']);
        $this->assertFalse(Cache::memo()->add('name', 'Adam', 60, tags: ['foo']));
        $this->assertSame('Jess', Cache::memo()->get('name'));
    }

    public function testTagInvalidationClearsTheStoreMemo(): void
    {
        Cache::put('untagged', 'Tim', 60);
        Cache::put('foo', 'Taylor', 60, tags: ['foo']);
        Cache::put('bar', 'Jess', 60, tags: ['bar']);

        Cache::memo()->get('untagged');
        Cache::memo()->get('foo');
        Cache::memo()->get('bar');

        Cache::put('untagged', 'Abigail', 60);
        Cache::put('bar', 'Nuno', 60, tags: ['bar']);

        Cache::memo()->invalidateTags(['foo']);

        $this->assertSame('Abigail', Cache::memo()->get('untagged'));
        $this->assertSame('Abigail', Cache::get('untagged'));
        $this->assertNull(Cache::memo()->get('foo'));
        $this->assertSame('Nuno', Cache::memo()->get('bar'));
    }

    public function testStoreFlushClearsExistingTaggedMemoizedCacheInstancesWithoutDispatchingTagFlushEvents(): void
    {
        $events = [];

        Event::listen([CacheFlushing::class, CacheFlushed::class], function (CacheFlushing|CacheFlushed $event) use (&$events): void {
            $events[] = $event;
        });

        Cache::put('name', 'Tim', 60, tags: ['foo']);

        $cache = Cache::memo();
        $cache->get('name');

        Cache::memo()->flush();

        $this->assertNull($cache->get('name'));
        $this->assertSame([CacheFlushing::class, CacheFlushed::class], array_map(get_class(...), $events));
        $this->assertSame([[], []], array_map(static fn (CacheFlushing|CacheFlushed $event): array => $event->tags, $events));
    }

    public function testItDispatchesDecoratedDriverEventsOnly(): void
    {
        $events = [];

        Event::listen([RetrievingKey::class, CacheMissed::class], function (CacheEvent $event) use (&$events): void {
            $events[] = $event;
        });

        Cache::memo()->get('name');
        Cache::memo()->get('name');

        $this->assertCount(2, $events);
        $this->assertInstanceOf(RetrievingKey::class, $events[0]);
        $this->assertSame('redis', $events[0]->storeName);
        $this->assertSame([], $events[0]->tags);
        $this->assertInstanceOf(CacheMissed::class, $events[1]);
        $this->assertSame('redis', $events[1]->storeName);
        $this->assertSame([], $events[1]->tags);
    }

    public function testStaleWhileRevalidateRefreshesSeparateTaggedKeys(): void
    {
        $this->freezeTime();
        Cache::staleWhileRevalidate('foo:name', 10, 20, 5, static fn () => 'foo-1', tags: ['foo']);
        Cache::staleWhileRevalidate('bar:name', 10, 20, 5, static fn () => 'bar-1', tags: ['bar']);

        $this->travel(11)->seconds();
        $this->assertSame('foo-1', Cache::memo()->staleWhileRevalidate('foo:name', 10, 20, 5, static fn () => 'foo-2', tags: ['foo']));
        $this->assertSame('bar-1', Cache::memo()->staleWhileRevalidate('bar:name', 10, 20, 5, static fn () => 'bar-2', tags: ['bar']));
        defer()->invoke();

        $this->assertSame('foo-2', Cache::get('foo:name'));
        $this->assertSame('bar-2', Cache::get('bar:name'));
    }

    public function testTagsShareTheMemoizedPlainKeys(): void
    {
        $events = [];

        Event::listen([RetrievingKey::class, CacheHit::class], function (CacheEvent $event) use (&$events): void {
            $events[] = $event;
        });

        Cache::put('name', 'Tim', 60, tags: ['people']);
        Cache::put('other', 'Taylor', 60);

        $this->assertSame('Tim', Cache::memo()->remember('name', 60, fn (): string => 'unused', tags: ['people']));
        $this->assertCount(2, $events);
        $this->assertSame([], $events[0]->tags);
        $this->assertSame([], $events[1]->tags);

        Cache::put('name', 'Abigail', 60);

        $this->assertSame('Tim', Cache::memo()->get('name'));
        $this->assertSame('Tim', Cache::memo()->remember('name', 60, fn (): string => 'unused', tags: ['people']));
        $this->assertCount(2, $events);

        Cache::memo()->put('name', 'Jess', 60, tags: ['people']);

        $this->assertSame('Jess', Cache::memo()->get('name'));

        Cache::memo()->get('other');
        Cache::put('other', 'Nuno', 60);
        Cache::memo()->invalidateTags(['people']);

        $this->assertNull(Cache::memo()->get('name'));
        $this->assertSame('Nuno', Cache::memo()->get('other'));
    }
}

enum MemoizedTagsTestKey
{
    case Name;
}
