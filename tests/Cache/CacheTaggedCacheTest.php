<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use DateInterval;
use DateTime;
use DateTimeImmutable;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\NullStore;
use Hypervel\Cache\Repository;
use Hypervel\Cache\TaggedCache;
use Hypervel\Cache\VersionedTagSet;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Tests\Cache\Fixtures\ExpectsReportedFailure;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

enum TaggedCacheTestKeyStringEnum: string
{
    case Counter = 'counter';
    case Total = 'total';
}

enum TaggedCacheTestKeyIntEnum: int
{
    case Zero = 0;
    case Key1 = 1;
    case Key2 = 2;
}

enum TaggedCacheTestKeyUnitEnum
{
    case hits;
    case misses;
}

class CacheTaggedCacheTest extends TestCase
{
    use ExpectsReportedFailure;
    use VerifiesDoubles;

    public function testCacheCanBeSavedWithMultipleTags(): void
    {
        $store = new ArrayStore;
        $tags = ['bop', 'zap'];
        $store->tags($tags)->put('foo', 'bar', 10);
        $this->assertSame('bar', $store->tags($tags)->get('foo'));
    }

    public function testCacheCanBeSetWithDatetimeArgument(): void
    {
        $store = new ArrayStore;
        $tags = ['bop', 'zap'];
        $duration = new DateTime;
        $duration->add(new DateInterval('PT10M'));
        $store->tags($tags)->put('foo', 'bar', $duration);
        $this->assertSame('bar', $store->tags($tags)->get('foo'));
    }

    public function testPutManyAcceptsDateIntervalTtl(): void
    {
        $store = new ArrayStore;

        $store->tags(['bop', 'zap'])->putMany([
            'foo' => 'bar',
            'baz' => 'qux',
        ], new DateInterval('PT10M'));

        $this->assertSame('bar', $store->tags(['bop', 'zap'])->get('foo'));
        $this->assertSame('qux', $store->tags(['bop', 'zap'])->get('baz'));
    }

    public function testPutManyAcceptsDateTimeInterfaceTtl(): void
    {
        $store = new ArrayStore;

        $store->tags(['bop', 'zap'])->putMany([
            'foo' => 'bar',
            'baz' => 'qux',
        ], (new DateTimeImmutable)->add(new DateInterval('PT10M')));

        $this->assertSame('bar', $store->tags(['bop', 'zap'])->get('foo'));
        $this->assertSame('qux', $store->tags(['bop', 'zap'])->get('baz'));
    }

    public function testTryPutManyReturnsTrueForEmptyInput(): void
    {
        $store = new ArrayStore;

        $this->assertTrue($store->tags(['bop', 'zap'])->tryPutMany([], 60));
    }

    public function testCacheSavedWithMultipleTagsCanBeFlushed(): void
    {
        $store = new ArrayStore;
        $tags1 = ['bop', 'zap'];
        $store->tags($tags1)->put('foo', 'bar', 10);
        $tags2 = ['bam', 'pow'];
        $store->tags($tags2)->put('foo', 'bar', 10);
        $store->tags('zap')->flush();
        $this->assertNull($store->tags($tags1)->get('foo'));
        $this->assertSame('bar', $store->tags($tags2)->get('foo'));
    }

    public function testVersionedTagResetAttemptsEveryTagAndAggregatesFalseResults(): void
    {
        $store = Double::for(Store::class)->strict();
        $store->expects('forever')
            ->with('tag:users:key', Argument::type('string'))
            ->returns(false);
        $store->expects('forever')
            ->with('tag:posts:key', Argument::type('string'))
            ->returns(true);

        $this->assertFalse((new VersionedTagSet($store, ['users', 'posts']))->reset());
    }

    public function testVersionedTagFlushAttemptsEveryTagAndTreatsMissingTagKeysAsSuccess(): void
    {
        $store = Double::for(Store::class)->strict();
        $store->expects('forget')->with('tag:users:key')->returns(false);
        $store->expects('forget')->with('tag:posts:key')->returns(true);

        $this->assertTrue((new VersionedTagSet($store, ['users', 'posts']))->flush());
    }

    public function testVersionedTagFlushUsesThePerTagExtensionPoint(): void
    {
        $tagSet = new class(Double::for(Store::class)->strict(), ['users', 'posts']) extends VersionedTagSet {
            public array $flushed = [];

            public function flushTag(string $name): string
            {
                $this->flushed[] = $name;

                return $name;
            }
        };

        $this->assertTrue($tagSet->flush());
        $this->assertSame(['users', 'posts'], $tagSet->flushed);
    }

    public function testVersionedFlushTagReturnsItsKeyWhenTheTagDoesNotExist(): void
    {
        $store = Double::for(Store::class)->strict();
        $store->expects('forget')->with('tag:users:key')->returns(false);

        $this->assertSame('tag:users:key', (new VersionedTagSet($store))->flushTag('users'));
    }

    public function testVersionedTagResetUsesTheWriteExtensionPoint(): void
    {
        $tagSet = new class(Double::for(Store::class)->strict(), ['users', 'posts']) extends VersionedTagSet {
            public array $written = [];

            protected function writeTagId(string $name, string $id): bool
            {
                $this->written[] = $name;

                return $name !== 'users';
            }
        };

        $this->assertFalse($tagSet->reset());
        $this->assertSame(['users', 'posts'], $tagSet->written);
    }

    public function testVersionedTagResetAttemptsLaterTagsAndRethrowsTheFirstException(): void
    {
        $firstException = new RuntimeException('users failed');
        $store = Double::for(Store::class)->strict();
        $store->expects('forever')
            ->with('tag:users:key', Argument::type('string'))
            ->throws($firstException);
        $store->expects('forever')
            ->with('tag:posts:key', Argument::type('string'))
            ->throws($this->expectReportedFailure('posts failed'));
        $store->expects('forever')
            ->with('tag:comments:key', Argument::type('string'))
            ->returns(true);

        try {
            (new VersionedTagSet($store, ['users', 'posts', 'comments']))->reset();
            $this->fail('Expected the first tag reset exception to be rethrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($firstException, $exception);
        }
    }

    public function testVersionedTagFlushAttemptsLaterTagsAndRethrowsTheFirstException(): void
    {
        $firstException = new RuntimeException('users failed');
        $store = Double::for(Store::class)->strict();
        $store->expects('forget')->with('tag:users:key')->throws($firstException);
        $store->expects('forget')
            ->with('tag:posts:key')
            ->throws($this->expectReportedFailure('posts failed'));
        $store->expects('forget')->with('tag:comments:key')->returns(true);

        try {
            (new VersionedTagSet($store, ['users', 'posts', 'comments']))->flush();
            $this->fail('Expected the first tag flush exception to be rethrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($firstException, $exception);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testVersionedTagResetStopsImmediatelyOnCancellation(bool $cleanupThrows): void
    {
        $cancellation = new CanceledException;
        if ($cleanupThrows) {
            $cancellation = new RuntimeException('Cleanup failed.', previous: $cancellation);
        }
        $store = Double::for(Store::class)->strict();
        $store->expects('forever')
            ->with('tag:users:key', Argument::type('string'))
            ->throws($cancellation);
        $store->expects('forever')->never()->with('tag:posts:key', Argument::type('string'));

        try {
            (new VersionedTagSet($store, ['users', 'posts']))->reset();
            $this->fail('Expected the tag reset cancellation to be rethrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testVersionedTagFlushStopsImmediatelyOnCancellation(bool $cleanupThrows): void
    {
        $cancellation = new CanceledException;
        if ($cleanupThrows) {
            $cancellation = new RuntimeException('Cleanup failed.', previous: $cancellation);
        }
        $store = Double::for(Store::class)->strict();
        $store->expects('forget')->with('tag:earlier:key')->throws($this->expectReportedFailure('Earlier tag failed.'));
        $store->expects('forget')->with('tag:users:key')->throws($cancellation);
        $store->expects('forget')->never()->with('tag:posts:key');

        try {
            (new VersionedTagSet($store, ['earlier', 'users', 'posts']))->flush();
            $this->fail('Expected the tag flush cancellation to be rethrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testResetTagReturnsGeneratedIdentifierWhenTheStoreRejectsTheWrite(): void
    {
        $identifier = (new VersionedTagSet(new NullStore, ['users']))->resetTag('users');

        $this->assertNotSame('', $identifier);
    }

    public function testFlushClearsOnlyTaggedNamespace(): void
    {
        $store = new ArrayStore;

        $store->put('foo', 'plain', 10);
        $store->tags(['bop'])->put('foo', 'tagged', 10);

        $tagged = $store->tags(['bop']);

        $this->assertInstanceOf(TaggedCache::class, $tagged);
        $tagged->flush();
        $this->assertSame('plain', $store->get('foo'));
        $this->assertNull($store->tags(['bop'])->get('foo'));
    }

    public function testTagFlushRemovesSentinelAndReRunsCallbackOnRememberNullable(): void
    {
        $store = new ArrayStore(serializesValues: true);
        $repo = new Repository($store);

        $repo->tags(['users'])->rememberNullable('profile', 60, fn () => null);

        $repo->tags(['users'])->flush();

        $invoked = false;
        $result = $repo->tags(['users'])->rememberNullable('profile', 60, function () use (&$invoked) {
            $invoked = true;
            return 'fresh';
        });

        $this->assertSame('fresh', $result);
        $this->assertTrue($invoked);
    }

    public function testTagsWithStringArgument(): void
    {
        $store = new ArrayStore;
        $store->tags('bop')->put('foo', 'bar', 10);
        $this->assertSame('bar', $store->tags('bop')->get('foo'));
    }

    public function testWithIncrement(): void
    {
        $store = new ArrayStore;
        $taggableStore = $store->tags('bop');

        $taggableStore->put('foo', 5, 10);

        $value = $taggableStore->increment('foo');
        $this->assertSame(6, $value);

        $value = $taggableStore->increment('foo');
        $this->assertSame(7, $value);

        $value = $taggableStore->increment('foo', 3);
        $this->assertSame(10, $value);

        $value = $taggableStore->increment('foo', -2);
        $this->assertSame(8, $value);

        $value = $taggableStore->increment('x');
        $this->assertSame(1, $value);

        $value = $taggableStore->increment('y', 10);
        $this->assertSame(10, $value);
    }

    public function testWithDecrement(): void
    {
        $store = new ArrayStore;
        $taggableStore = $store->tags('bop');

        $taggableStore->put('foo', 50, 10);

        $value = $taggableStore->decrement('foo');
        $this->assertSame(49, $value);

        $value = $taggableStore->decrement('foo');
        $this->assertSame(48, $value);

        $value = $taggableStore->decrement('foo', 3);
        $this->assertSame(45, $value);

        $value = $taggableStore->decrement('foo', -2);
        $this->assertSame(47, $value);

        $value = $taggableStore->decrement('x');
        $this->assertSame(-1, $value);

        $value = $taggableStore->decrement('y', 10);
        $this->assertSame(-10, $value);
    }

    public function testMany(): void
    {
        $store = $this->getTestCacheStoreWithTagValues();

        $values = $store->tags(['fruit'])->many(['a', 'e', 'b', 'd', 'c']);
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

        $values = $store->tags(['fruit'])->many([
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

        $values = $store->tags(['fruit'])->many([TestTaggedCacheKey::A, TestTaggedCacheKey::E, TestTaggedCacheKey::B]);
        $this->assertSame([
            'a' => 'apple',
            'e' => null,
            'b' => 'banana',
        ], $values);
    }

    public function testManyWithEnumKeysAndDefaultValues(): void
    {
        $store = $this->getTestCacheStoreWithTagValues();

        $values = $store->tags(['fruit'])->many([
            'e' => 547,
            'x' => 'hello world!',
            TestTaggedCacheKey::A,
            TestTaggedCacheKey::D,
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

        $values = $store->tags(['fruit'])->get([TestTaggedCacheKey::A, TestTaggedCacheKey::E]);
        $this->assertSame([
            'a' => 'apple',
            'e' => null,
        ], $values);
    }

    public function testGetMany(): void
    {
        $store = $this->getTestCacheStoreWithTagValues();

        $values = $store->tags(['fruit'])->getMany(['a', 'e', 'b', 'd', 'c']);
        $this->assertSame([
            'a' => 'apple',
            'e' => null,
            'b' => 'banana',
            'd' => null,
            'c' => 'orange',
        ], $values);

        $values = $store->tags(['fruit', 'color'])->getMany(['a', 'e', 'b', 'd', 'c']);
        $this->assertSame([
            'a' => 'red',
            'e' => 'blue',
            'b' => null,
            'd' => 'yellow',
            'c' => null,
        ], $values);
    }

    public function testGetManyWithDefaultValue(): void
    {
        $store = $this->getTestCacheStoreWithTagValues();

        $values = $store->tags(['fruit', 'color'])->getMany(['a', 'e', 'b', 'd', 'c'], 547);
        $this->assertSame([
            'a' => 'red',
            'e' => 'blue',
            'b' => 547,
            'd' => 'yellow',
            'c' => 547,
        ], $values);
    }

    public function testTagsWithIncrementCanBeFlushed(): void
    {
        $store = new ArrayStore;
        $store->tags('bop')->increment('foo', 5);
        $this->assertEquals(5, $store->tags('bop')->get('foo'));
        $store->tags('bop')->flush();
        $this->assertNull($store->tags('bop')->get('foo'));
    }

    public function testTagsWithDecrementCanBeFlushed(): void
    {
        $store = new ArrayStore;
        $store->tags('bop')->decrement('foo', 5);
        $this->assertEquals(-5, $store->tags('bop')->get('foo'));
        $store->tags('bop')->flush();
        $this->assertNull($store->tags('bop')->get('foo'));
    }

    public function testTagsCacheForever(): void
    {
        $store = new ArrayStore;
        $tags = ['bop', 'zap'];
        $store->tags($tags)->put('foo', 'bar', ttl: null);
        $this->assertSame('bar', $store->tags($tags)->get('foo'));
    }

    public function testFlushingAClonedTaggedCacheLeavesTheOriginalIntact(): void
    {
        $tagged = (new Repository(new ArrayStore))->tags('group');
        $tagged->put('key', 'value', 60);

        $copy = clone $tagged;
        $copy->flush();

        $this->assertNull($copy->get('key'));
        $this->assertNull($copy->tags('group')->get('key'));
        $this->assertSame('value', $tagged->get('key'));
    }

    public function testIncrementAcceptsStringBackedEnum(): void
    {
        $store = new ArrayStore;
        $taggableStore = $store->tags('bop');

        $taggableStore->put(TaggedCacheTestKeyStringEnum::Counter, 5, 10);

        $value = $taggableStore->increment(TaggedCacheTestKeyStringEnum::Counter);

        $this->assertSame(6, $value);
        $this->assertSame(6, $taggableStore->get('counter'));
    }

    public function testIncrementAcceptsUnitEnum(): void
    {
        $store = new ArrayStore;
        $taggableStore = $store->tags('bop');

        $taggableStore->put('hits', 10, 10);

        $value = $taggableStore->increment(TaggedCacheTestKeyUnitEnum::hits);

        $this->assertSame(11, $value);
    }

    public function testIncrementAcceptsIntegerBackedEnum(): void
    {
        $store = new ArrayStore;
        $taggableStore = $store->tags('bop');
        $taggableStore->put(TaggedCacheTestKeyIntEnum::Zero, 5, 10);

        $this->assertSame(6, $taggableStore->increment(TaggedCacheTestKeyIntEnum::Zero));
        $this->assertSame(6, $taggableStore->get('0'));
    }

    public function testDecrementAcceptsStringBackedEnum(): void
    {
        $store = new ArrayStore;
        $taggableStore = $store->tags('bop');

        $taggableStore->put(TaggedCacheTestKeyStringEnum::Counter, 50, 10);

        $value = $taggableStore->decrement(TaggedCacheTestKeyStringEnum::Counter);

        $this->assertSame(49, $value);
        $this->assertSame(49, $taggableStore->get('counter'));
    }

    public function testDecrementAcceptsUnitEnum(): void
    {
        $store = new ArrayStore;
        $taggableStore = $store->tags('bop');

        $taggableStore->put('misses', 20, 10);

        $value = $taggableStore->decrement(TaggedCacheTestKeyUnitEnum::misses);

        $this->assertSame(19, $value);
    }

    public function testDecrementAcceptsIntegerBackedEnum(): void
    {
        $store = new ArrayStore;
        $taggableStore = $store->tags('bop');
        $taggableStore->put(TaggedCacheTestKeyIntEnum::Key1, 10, 10);

        $this->assertSame(9, $taggableStore->decrement(TaggedCacheTestKeyIntEnum::Key1));
        $this->assertSame(9, $taggableStore->get('1'));
    }

    private function getTestCacheStoreWithTagValues(): ArrayStore
    {
        $store = new ArrayStore;

        $tags = ['fruit'];
        $store->tags($tags)->put('a', 'apple', 10);
        $store->tags($tags)->put('b', 'banana', 10);
        $store->tags($tags)->put('c', 'orange', 10);

        $tags = ['fruit', 'color'];
        $store->tags($tags)->putMany([
            'a' => 'red',
            'd' => 'yellow',
            'e' => 'blue',
        ], 10);

        $tags = ['sizes', 'shirt'];
        $store->tags($tags)->putMany([
            'a' => 'small',
            'b' => 'medium',
            'c' => 'large',
        ], 10);

        return $store;
    }
}

enum TestTaggedCacheKey: string
{
    case A = 'a';
    case B = 'b';
    case D = 'd';
    case E = 'e';
}
