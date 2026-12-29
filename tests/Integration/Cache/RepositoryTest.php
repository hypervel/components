<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache;

use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Events\KeyWritten;
use Hypervel\Cache\Lock;
use Hypervel\Cache\Repository;
use Hypervel\Foundation\Testing\LazilyRefreshDatabase;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Testbench\TestCase;

#[WithMigration('cache')]
class RepositoryTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function testStaleWhileRevalidate(): void
    {
        CarbonImmutable::setTestNow('2000-01-01 00:00:00');
        $cache = Cache::driver('array');
        $count = 0;

        $load = function () use (&$count): int {
            return ++$count;
        };
        $read = fn () => $cache->staleWhileRevalidate('foo', 10, 20, 5, $load);

        $this->assertSame(1, $read());
        $this->assertSame(1, $read());
        $this->assertCount(0, defer());
        $this->assertSame(1, $cache->get('foo'));

        $this->travel(10)->seconds();
        $this->assertSame(1, $read());
        $this->assertSame(1, $read());
        $this->assertCount(1, defer());
        $this->assertSame(1, $cache->get('foo'));

        defer()->invoke();
        $this->assertCount(0, defer());
        $this->assertSame(2, $cache->get('foo'));
        $this->assertSame(2, $read());
        $this->assertCount(0, defer());

        $this->travel(20)->seconds();
        $this->assertSame(3, $read());
        $this->assertCount(0, defer());
        $this->assertSame(3, $cache->get('foo'));

        $this->travel(11)->seconds();
        $this->assertSame(3, $read());
        $this->assertCount(1, defer());
        $lock = $cache->lock('hypervel:cache:swr:lock:foo', 5);
        $this->assertTrue($lock->acquire());
        defer()->first()();
        $this->assertSame(3, $cache->get('foo'));
        $this->assertCount(1, defer());

        $this->travel(6)->seconds();
        defer()->invoke();
        $this->assertCount(0, defer());
        $this->assertSame(4, $cache->get('foo'));

        $this->travel(11)->seconds();
        $this->assertSame(4, $read());
        $this->assertCount(1, defer());
        $cache->forget('foo');
        $cache->staleWhileRevalidate('foo', 10, 20, 5, fn () => 99);
        defer()->invoke();

        $this->assertSame(99, $read());
        $this->assertCount(0, defer());
        $this->assertSame(99, $cache->get('foo'));
        $this->assertSame(4, $count);
    }

    public function testRefreshSkipsForgottenExpiredAndReplacedEntriesEvenInTheSameSecond(): void
    {
        $this->freezeTime();
        $cache = Cache::driver('array');
        $calls = 0;

        foreach (['forgotten', 'expired', 'plain', 'refilled'] as $key) {
            $cache->staleWhileRevalidate($key, 0, $key === 'expired' ? 1 : 10, 5, fn () => 'old');
            $cache->staleWhileRevalidate($key, 0, 10, 5, function () use (&$calls) {
                return ++$calls;
            });
        }

        $cache->forget('forgotten');
        $cache->put('plain', 'new', 10);
        $cache->forget('refilled');
        $cache->staleWhileRevalidate('refilled', 0, 10, 5, fn () => 'fresh');
        $this->travel(2)->seconds();
        defer()->invoke();

        $this->assertSame(0, $calls);
        $this->assertSame([
            'forgotten' => null,
            'expired' => null,
            'plain' => 'new',
            'refilled' => 'fresh',
        ], $cache->many(['forgotten', 'expired', 'plain', 'refilled']));
    }

    public function testSameKeyOnIndependentStoresRefreshesBothValues(): void
    {
        $stores = [new Repository(new ArrayStore), new Repository(new ArrayStore)];
        foreach ($stores as $index => $cache) {
            $cache->staleWhileRevalidate('key', 0, 20, 5, fn () => 'old');
            $cache->staleWhileRevalidate('key', 0, 20, 5, fn () => $index);
        }

        defer()->invoke();

        $this->assertSame(0, $stores[0]->get('key'));
        $this->assertSame(1, $stores[1]->get('key'));
    }

    public function testForgettingAnEntryAllowsImmediateRefill(): void
    {
        $cache = Cache::driver('array');
        $count = 0;

        $value = $cache->staleWhileRevalidate('count', 5, 10, 5, function () use (&$count): int {
            $count = 1;

            return $count;
        });

        $this->assertSame(1, $value);
        $this->assertSame(1, $count);

        $cache->forget('count');

        $value = $cache->staleWhileRevalidate('count', 5, 10, 5, function () use (&$count): int {
            $count = 2;

            return $count;
        });
        $this->assertSame(2, $value);
        $this->assertSame(2, $count);
    }

    public function testForgetAndExpiryClearRefreshableEntriesFromDatabaseCache(): void
    {
        $this->freezeTime();
        $cache = Cache::driver('database');

        $cache->staleWhileRevalidate('count', 5, 10, 5, fn (): int => 1);

        $this->assertTrue($cache->has('count'));
        $this->assertSame(1, $cache->getConnection()->table('cache')->count());

        $cache->forget('count');

        $this->assertEmpty($cache->getConnection()->table('cache')->get());
        $this->assertTrue($cache->missing('count'));

        $cache->staleWhileRevalidate('count', 5, 10, 5, fn (): int => 1);

        $this->assertTrue($cache->has('count'));

        $this->travel(20)->seconds();
        $cache->forgetIfExpired('count');

        $this->assertEmpty($cache->getConnection()->table('cache')->get());
        $this->assertTrue($cache->missing('count'));
    }

    public function testForgetAndExpiryClearRefreshableEntriesFromFileDriver(): void
    {
        $this->freezeTime();
        $cache = Cache::driver('file');

        $cache->staleWhileRevalidate('count', 5, 10, 5, fn (): int => 1);

        $this->assertTrue($cache->has('count'));

        $cache->forget('count');

        $this->assertFalse($cache->getFilesystem()->exists($cache->path('count')));
        $this->assertTrue($cache->missing('count'));

        $cache->staleWhileRevalidate('count', 5, 10, 5, fn (): int => 1);

        $this->assertTrue($cache->has('count'));

        $this->travel(20)->seconds();

        $this->assertTrue($cache->missing('count'));
        $this->assertFalse($cache->getFilesystem()->exists($cache->path('count')));
    }

    public function testItCanAlwaysDefer(): void
    {
        $this->freezeTime();
        $cache = Cache::driver('array');
        $count = 0;

        // Cache is empty. The value should be populated...
        $cache->staleWhileRevalidate('foo', 10, 20, 5, function () use (&$count): int {
            return ++$count;
        }, alwaysDefer: true);

        $this->assertCount(0, defer());

        CarbonImmutable::setTestNow(now()->addSeconds(11));

        // Second callback should defer with always now true
        $cache->staleWhileRevalidate('foo', 10, 20, 5, function () use (&$count): int {
            return ++$count;
        }, alwaysDefer: true);

        $this->assertCount(1, defer());
        $this->assertTrue(defer()->first()->always);
    }

    public function testItRoundsDateTimeValuesToAccountForTimePassedDuringScriptExecution(): void
    {
        // do not freeze time as this test depends on time progressing duration execution.
        $cache = Cache::driver('array');
        $events = [];
        Event::listen(function (KeyWritten $event) use (&$events): void {
            $events[] = $event;
        });

        $result = $cache->put('foo', 'bar', now()->addSecond());

        $this->assertTrue($result);
        $this->assertCount(1, $events);
        $this->assertSame('foo', $events[0]->key);
        $this->assertSame(1, $events[0]->seconds);
    }

    public function testFakedCacheEventsAreStillRecordedWithoutRealListeners(): void
    {
        Event::fake([KeyWritten::class]);

        Cache::driver('array')->put('foo', 'bar', 60);

        Event::assertDispatched(KeyWritten::class, function (KeyWritten $event): bool {
            return $event->key === 'foo'
                && $event->value === 'bar'
                && $event->seconds === 60;
        });
    }

    public function testWorksWithEnumKey(): void
    {
        $cache = Cache::driver('array');

        // put / get / has / missing
        $cache->put(TestCacheKey::Foo, 'value');
        $this->assertSame('value', $cache->get(TestCacheKey::Foo));
        $this->assertSame(['foo' => 'value', 'bar' => null], $cache->get([TestCacheKey::Foo, TestCacheKey::Bar]));
        $this->assertTrue($cache->has(TestCacheKey::Foo));
        $this->assertFalse($cache->missing(TestCacheKey::Foo));

        // pull
        $this->assertSame('value', $cache->pull(TestCacheKey::Foo));
        $this->assertNull($cache->get(TestCacheKey::Foo));

        // add
        $this->assertTrue($cache->add(TestCacheKey::Foo, 'added', 3600));
        $this->assertFalse($cache->add(TestCacheKey::Foo, 'duplicate', 3600));
        $this->assertSame('added', $cache->get(TestCacheKey::Foo));

        // forever
        $cache->forever(TestCacheKey::Bar, 'forever');
        $this->assertSame('forever', $cache->get(TestCacheKey::Bar));

        // remember / rememberForever / sear
        $this->assertSame('remember', $cache->remember(TestCacheKey::Baz, 3600, fn (): string => 'remember'));
        $this->assertSame('forever', $cache->rememberForever(TestCacheKey::Qux, fn (): string => 'forever'));
        $this->assertSame('forever', $cache->sear(TestCacheKey::Qux, fn (): string => 'ignored'));

        // increment / decrement
        $cache->put(TestCacheKey::Foo, 5);
        $this->assertSame(6, $cache->increment(TestCacheKey::Foo));
        $this->assertSame(5, $cache->decrement(TestCacheKey::Foo));

        // forget
        $cache->put(TestCacheKey::Foo, 'x');
        $this->assertTrue($cache->forget(TestCacheKey::Foo));
        $this->assertNull($cache->get(TestCacheKey::Foo));

        $this->assertSame('fresh', $cache->staleWhileRevalidate(TestCacheKey::Foo, 5, 10, 5, fn (): string => 'fresh'));
        $this->assertSame('overlapping', $cache->withoutOverlapping(TestCacheKey::Foo, fn (): string => 'overlapping', lockFor: 5));

        // many / getMultiple
        $cache->clear();
        $this->assertSame(['foo' => null, 'bar' => null, 'baz' => null], $cache->many([TestCacheKey::Foo, TestCacheKey::Bar, TestCacheKey::Baz]));
        $this->assertSame(['foo' => 'default', 'qux' => 'default'], $cache->getMultiple([TestCacheKey::Foo, TestCacheKey::Qux], 'default'));
    }

    public function testStaleWhileRevalidateDeferLabelIsScopedToTagGroup(): void
    {
        CarbonImmutable::setTestNow('2000-01-01 00:00:00');

        $users = Cache::driver('array')->tags(['users']);
        $posts = Cache::driver('array')->tags(['posts']);

        // Populate both tagged caches with the same raw key.
        $users->staleWhileRevalidate('profile', 10, 20, 5, fn (): string => 'users');
        $posts->staleWhileRevalidate('profile', 10, 20, 5, fn (): string => 'posts');

        $this->assertCount(0, defer());

        // Advance past the "fresh" TTL — both entries are now stale.
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(11));

        $users->staleWhileRevalidate('profile', 10, 20, 5, fn (): string => 'users-refreshed');
        $posts->staleWhileRevalidate('profile', 10, 20, 5, fn (): string => 'posts-refreshed');

        // Each tagged cache must register its own deferred callback. Before the
        // fix, both calls produced the same defer label so one would be silently
        // dropped by DeferredCallbackCollection::forgetDuplicates(), leaving only
        // one refresh in the queue instead of two.
        $this->assertCount(2, defer());

        defer()->invoke();

        $this->assertSame('users-refreshed', $users->get('profile'));
        $this->assertSame('posts-refreshed', $posts->get('profile'));
    }

    public function testStaleWhileRevalidateLockIsScopedToTagGroup(): void
    {
        CarbonImmutable::setTestNow('2000-01-01 00:00:00');

        $store = Cache::driver('array');
        $users = $store->tags(['users']);
        $posts = $store->tags(['posts']);

        // Populate both tagged caches with the same raw key.
        $users->staleWhileRevalidate('profile', 10, 20, 5, fn (): string => 'users');
        $posts->staleWhileRevalidate('profile', 10, 20, 5, fn (): string => 'posts');

        // Make both stale.
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(11));

        $users->staleWhileRevalidate('profile', 10, 20, 5, fn (): string => 'users-refreshed');
        $posts->staleWhileRevalidate('profile', 10, 20, 5, fn (): string => 'posts-refreshed');

        $this->assertCount(2, defer());

        // Hold the users-tag lock so only the posts refresh can run.
        $usersLockKey = 'hypervel:cache:swr:lock:' . $users->taggedItemKey('profile');
        $usersLock = $store->lock($usersLockKey);
        $this->assertTrue($usersLock->acquire());

        defer()->invoke();

        // The users refresh was skipped because its lock was held.
        $this->assertSame('users', $users->get('profile'));

        // The posts refresh ran independently because its lock key is different.
        $this->assertSame('posts-refreshed', $posts->get('profile'));

        $usersLock->release();
    }

    public function testRememberNullableRoundTripsThroughDefaultStore(): void
    {
        $cache = Cache::driver('array');

        $count = 0;
        $result1 = $cache->rememberNullable('k', 60, function () use (&$count): null {
            ++$count;
            return null;
        });
        $result2 = $cache->rememberNullable('k', 60, function () use (&$count): null {
            ++$count;
            return null;
        });

        $this->assertNull($result1);
        $this->assertNull($result2);
        $this->assertSame(1, $count);
    }

    public function testHasReturnsFalseForCachedNullSentinelViaRealStore(): void
    {
        $cache = Cache::driver('array');

        $cache->rememberNullable('k', 60, fn (): null => null);

        $this->assertFalse($cache->has('k'));
        $this->assertTrue($cache->missing('k'));
    }

    public function testPutOverwritesCachedNullSentinelEndToEnd(): void
    {
        $cache = Cache::driver('array');

        $cache->rememberNullable('k', 60, fn (): null => null);
        $cache->put('k', 'real', 60);

        $this->assertSame('real', $cache->get('k'));
        $this->assertTrue($cache->has('k'));
    }

    public function testTtlExpiryOnSentinelStoredKeyReRunsCallback(): void
    {
        $this->freezeTime();
        $cache = Cache::driver('array');

        $cache->rememberNullable('k', 60, fn (): null => null);

        $this->travel(61)->seconds();

        $invoked = false;
        $result = $cache->rememberNullable('k', 60, function () use (&$invoked): string {
            $invoked = true;
            return 'fresh';
        });

        $this->assertSame('fresh', $result);
        $this->assertTrue($invoked);
    }

    public function testStaleWhileRevalidateNullableStaleHitUnwrapsAndTriggersRefresh(): void
    {
        CarbonImmutable::setTestNow('2000-01-01 00:00:00');
        $cache = Cache::driver('array');

        $count = 0;

        $value = $cache->staleWhileRevalidateNullable('foo', 10, 20, 5, function () use (&$count): null {
            ++$count;
            return null;
        });
        $this->assertNull($value);
        $this->assertSame(1, $count);
        $this->assertSame([null, true], $cache->rememberWithWarmth('foo', 10, fn () => $this->fail()));

        CarbonImmutable::setTestNow(now()->addSeconds(11));
        $value = $cache->staleWhileRevalidateNullable('foo', 10, 20, 5, function () use (&$count): null {
            ++$count;
            return null;
        });
        $this->assertNull($value);
        $this->assertSame(1, $count, 'Callback must not run inline on stale hit — refresh is deferred');
        $this->assertCount(1, defer());

        defer()->invoke();
        $this->assertSame(2, $count);
        $this->assertSame([null, true], $cache->rememberWithWarmth('foo', 10, fn () => $this->fail()));
    }
}

enum TestCacheKey: string
{
    case Foo = 'foo';
    case Bar = 'bar';
    case Baz = 'baz';
    case Qux = 'qux';
}
