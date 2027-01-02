<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use DateInterval;
use DateTime;
use DateTimeImmutable;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\NullStore;
use Hypervel\Cache\Repository;
use Hypervel\Cache\StackStore;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use UnitEnum;

enum CacheTagsTestKeyStringEnum: string
{
    case Counter = 'counter';
}

enum CacheTagsTestKeyIntEnum: int
{
    case Zero = 0;
    case Key1 = 1;
}

enum CacheTagsTestKeyUnitEnum
{
    case hits;
    case misses;
}

class CacheTagsTest extends TestCase
{
    public function testElapsedStoreWritesForgetSingleAndBatchedKeys(): void
    {
        foreach ([new ArrayStore, new WorkerArrayStore, new StackStore([new ArrayStore, new WorkerArrayStore]), new NullStore] as $store) {
            $store->putMany(['a' => 1, 'b' => 2, 'c' => 3, '0' => 4], null, ['items']);

            $this->assertTrue($store->put('a', 9, -1, ['items']));
            $this->assertTrue($store->putMany(['b' => 9, '0' => 9], 0, ['items']));
            $this->assertTrue($store->touch('c', 0));
            $this->assertSame(['a' => null, 'b' => null, 'c' => null, 0 => null], $store->many(['a', 'b', 'c', '0']));
        }
    }

    public function testCacheCanBeSavedWithMultipleTags(): void
    {
        $store = new Repository(new ArrayStore);
        $tags = ['bop', 'zap'];
        $store->put('foo', 'bar', 10, tags: $tags);
        $this->assertSame('bar', $store->get('foo'));
    }

    public function testCacheCanBeSetWithDatetimeArgument(): void
    {
        $store = new Repository(new ArrayStore);
        $tags = ['bop', 'zap'];
        $duration = new DateTime;
        $duration->add(new DateInterval('PT10M'));
        $store->put('foo', 'bar', $duration, tags: $tags);
        $this->assertSame('bar', $store->get('foo'));
    }

    public function testPutManyAcceptsDateIntervalTtl(): void
    {
        $store = new Repository(new ArrayStore);

        $store->putMany([
            'foo' => 'bar',
            'baz' => 'qux',
        ], new DateInterval('PT10M'), tags: ['bop', 'zap']);

        $this->assertSame('bar', $store->get('foo'));
        $this->assertSame('qux', $store->get('baz'));
    }

    public function testPutManyAcceptsDateTimeInterfaceTtl(): void
    {
        $store = new Repository(new ArrayStore);

        $store->putMany([
            'foo' => 'bar',
            'baz' => 'qux',
        ], (new DateTimeImmutable)->add(new DateInterval('PT10M')), tags: ['bop', 'zap']);

        $this->assertSame('bar', $store->get('foo'));
        $this->assertSame('qux', $store->get('baz'));
    }

    public function testTryPutManyReturnsTrueForEmptyInput(): void
    {
        $store = new Repository(new ArrayStore);

        $this->assertTrue($store->tryPutMany([], 60, tags: ['bop', 'zap']));
    }

    public function testInvalidationRemovesEntriesWithAnyOfTheRequestedTags(): void
    {
        $cache = new Repository(new ArrayStore);
        $cache->put('first', 'bar', 10, tags: ['bop', 'zap']);
        $cache->put('second', 'baz', null, tags: ['bam', 'pow']);
        $cache->put('other', 'keep', 10, tags: ['bop', 'bam']);
        $cache->put('plain', 'keep', null);

        $cache->invalidateTags(['zap', 'missing', 'pow']);

        $this->assertSame(
            ['first' => null, 'second' => null, 'other' => 'keep', 'plain' => 'keep'],
            $cache->getMany(['first', 'second', 'other', 'plain'])
        );
    }

    public function testOnlyASuccessfulReplacementChangesMembership(): void
    {
        $cache = new Repository(new ArrayStore);
        $cache->put('key', 'initial', null, tags: ['first']);
        $this->assertFalse($cache->add('key', 'losing', 60, tags: ['second']));
        $this->assertSame('initial', $cache->remember('key', 60, fn () => 'new', tags: ['second']));
        $cache->invalidateTags(['second']);
        $this->assertSame('initial', $cache->get('key'));
        $cache->invalidateTags(['first']);
        $this->assertTrue($cache->add('key', 'added', null, tags: ['first']));

        $cache->put('key', 'replacement', 60, tags: ['second']);
        $cache->invalidateTags(['first']);
        $this->assertSame('replacement', $cache->get('key'));
        $cache->put('key', 'plain', null);
        $cache->invalidateTags(['second']);
        $this->assertSame('plain', $cache->get('key'));
    }

    public function testTagFlushRemovesSentinelAndReRunsCallbackOnRememberNullable(): void
    {
        $store = new ArrayStore(serializesValues: true);
        $repo = new Repository($store);

        $repo->rememberNullable('profile', 60, fn () => null, tags: ['users']);

        $repo->invalidateTags(['users']);

        $invoked = false;
        $result = $repo->rememberNullable('profile', 60, function () use (&$invoked) {
            $invoked = true;
            return 'fresh';
        }, tags: ['users']);

        $this->assertSame('fresh', $result);
        $this->assertTrue($invoked);
    }

    public function testWithIncrement(): void
    {
        $store = new Repository(new ArrayStore);

        $store->put('foo', 5, 10, tags: ['bop']);

        $value = $store->increment('foo');
        $this->assertSame(6, $value);

        $value = $store->increment('foo');
        $this->assertSame(7, $value);

        $value = $store->increment('foo', 3);
        $this->assertSame(10, $value);

        $value = $store->increment('foo', -2);
        $this->assertSame(8, $value);

        $value = $store->increment('x', tags: ['bop']);
        $this->assertSame(1, $value);

        $value = $store->increment('y', 10, tags: ['bop']);
        $this->assertSame(10, $value);
    }

    public function testWithNegativeIncrement(): void
    {
        $store = new Repository(new ArrayStore);

        $store->put('foo', 50, 10, tags: ['bop']);

        $value = $store->increment('foo', -1);
        $this->assertSame(49, $value);

        $value = $store->increment('foo', -1);
        $this->assertSame(48, $value);

        $value = $store->increment('foo', -3);
        $this->assertSame(45, $value);

        $value = $store->increment('foo', 2);
        $this->assertSame(47, $value);

        $value = $store->increment('x', -1, tags: ['bop']);
        $this->assertSame(-1, $value);

        $value = $store->increment('y', -10, tags: ['bop']);
        $this->assertSame(-10, $value);
    }

    public function testMany(): void
    {
        $store = $this->getTestCacheStoreWithTagValues();

        $values = $store->many(['a', 'e', 'b', 'd', 'c']);
        $this->assertSame([
            'a' => 'apple',
            'e' => null,
            'b' => 'banana',
            'd' => null,
            'c' => 'orange',
        ], $values);
    }

    public function testManyWithDefaultValues(): void
    {
        $store = $this->getTestCacheStoreWithTagValues();

        $values = $store->many([
            'a' => 147,
            'e' => 547,
            'b' => 'hello world!',
            'x' => 'hello world!',
            'd',
            'c',
        ]);
        $this->assertSame([
            'a' => 'apple',
            'e' => 547,
            'b' => 'banana',
            'x' => 'hello world!',
            'd' => null,
            'c' => 'orange',
        ], $values);
    }

    public function testManyWithEnumKeys(): void
    {
        $store = $this->getTestCacheStoreWithTagValues();

        $values = $store->many([CacheTagsBatchKey::A, CacheTagsBatchKey::E, CacheTagsBatchKey::B]);
        $this->assertSame([
            'a' => 'apple',
            'e' => null,
            'b' => 'banana',
        ], $values);
    }

    public function testManyWithEnumKeysAndDefaultValues(): void
    {
        $store = $this->getTestCacheStoreWithTagValues();

        $values = $store->many([
            'e' => 547,
            'x' => 'hello world!',
            CacheTagsBatchKey::A,
            CacheTagsBatchKey::D,
        ]);
        $this->assertSame([
            'e' => 547,
            'x' => 'hello world!',
            'a' => 'apple',
            'd' => null,
        ], $values);
    }

    public function testGetWithArrayOfEnumKeys(): void
    {
        $store = $this->getTestCacheStoreWithTagValues();

        $values = $store->get([CacheTagsBatchKey::A, CacheTagsBatchKey::E]);
        $this->assertSame([
            'a' => 'apple',
            'e' => null,
        ], $values);
    }

    public function testGetMany(): void
    {
        $store = $this->getTestCacheStoreWithTagValues();

        $values = $store->getMany(['a', 'e', 'b', 'd', 'c']);
        $this->assertSame([
            'a' => 'apple',
            'e' => null,
            'b' => 'banana',
            'd' => null,
            'c' => 'orange',
        ], $values);

        $values = $store->getMany(['color:a', 'color:e', 'color:b', 'color:d', 'color:c']);
        $this->assertSame([
            'color:a' => 'red',
            'color:e' => 'blue',
            'color:b' => null,
            'color:d' => 'yellow',
            'color:c' => null,
        ], $values);
    }

    public function testGetManyWithDefaultValue(): void
    {
        $store = $this->getTestCacheStoreWithTagValues();

        $values = $store->getMany(['color:a', 'color:e', 'color:b', 'color:d', 'color:c'], 547);
        $this->assertSame([
            'color:a' => 'red',
            'color:e' => 'blue',
            'color:b' => 547,
            'color:d' => 'yellow',
            'color:c' => 547,
        ], $values);
    }

    #[TestWith([5])]
    #[TestWith([-5])]
    public function testCounterPreservesTagsUntilExplicitlyReplaced(int $amount): void
    {
        $cache = new Repository(new ArrayStore);
        $this->assertSame($amount, $cache->increment('foo', $amount, tags: ['first']));
        $this->assertSame($amount, $cache->get('foo'));
        $cache->invalidateTags(['first']);
        $this->assertNull($cache->get('foo'));

        $cache->put('foo', 0, null, tags: ['first']);
        $this->assertSame($amount, $cache->increment('foo', $amount, tags: ['second']));
        $cache->invalidateTags(['first']);
        $this->assertSame(2 * $amount, $cache->increment('foo', $amount));
        $cache->invalidateTags(['second']);
        $this->assertNull($cache->get('foo'));
    }

    public function testTagsCacheForever(): void
    {
        $store = new Repository(new ArrayStore);
        $tags = ['bop', 'zap'];
        $store->put('foo', 'bar', ttl: null, tags: $tags);
        $this->assertSame('bar', $store->get('foo'));
    }

    public function testFlushingAClonedTaggedCacheLeavesTheOriginalIntact(): void
    {
        $tagged = new Repository(new ArrayStore);
        $tagged->put('key', 'value', 60, tags: ['group']);

        $copy = clone $tagged;
        $copy->invalidateTags(['group']);

        $this->assertNull($copy->get('key'));
        $this->assertSame('value', $tagged->get('key'));
    }

    #[TestWith([CacheTagsTestKeyStringEnum::Counter, 'counter', 5, 1, 6])]
    #[TestWith([CacheTagsTestKeyStringEnum::Counter, 'counter', 50, -1, 49])]
    #[TestWith([CacheTagsTestKeyUnitEnum::hits, 'hits', 10, 1, 11])]
    #[TestWith([CacheTagsTestKeyUnitEnum::misses, 'misses', 20, -1, 19])]
    #[TestWith([CacheTagsTestKeyIntEnum::Zero, '0', 5, 1, 6])]
    #[TestWith([CacheTagsTestKeyIntEnum::Key1, '1', 10, -1, 9])]
    public function testSignedIncrementAcceptsEnumKeys(UnitEnum $key, string $name, int $initial, int $amount, int $expected): void
    {
        $cache = new Repository(new ArrayStore);
        $cache->put($key, $initial, 10, tags: ['bop']);

        $this->assertSame($expected, $cache->increment($key, $amount));
        $this->assertSame($expected, $cache->get($name));
    }

    private function getTestCacheStoreWithTagValues(): Repository
    {
        $store = new Repository(new ArrayStore);
        $store->putMany(['a' => 'apple', 'b' => 'banana', 'c' => 'orange'], 10, tags: ['fruit']);
        $store->putMany(['color:a' => 'red', 'color:d' => 'yellow', 'color:e' => 'blue'], 10, tags: ['fruit', 'color']);

        return $store;
    }
}

enum CacheTagsBatchKey: string
{
    case A = 'a';
    case B = 'b';
    case D = 'd';
    case E = 'e';
}
