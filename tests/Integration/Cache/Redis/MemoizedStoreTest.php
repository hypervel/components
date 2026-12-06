<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use BadMethodCallException;
use Hypervel\Cache\Events\CacheEvent;
use Hypervel\Cache\Events\CacheMissed;
use Hypervel\Cache\Events\ForgettingKey;
use Hypervel\Cache\Events\KeyForgotten;
use Hypervel\Cache\Events\KeyWritten;
use Hypervel\Cache\Events\RetrievingKey;
use Hypervel\Cache\Events\RetrievingManyKeys;
use Hypervel\Cache\Events\WritingKey;
use Hypervel\Cache\NullSentinel;
use Hypervel\Cache\Repository;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\Config;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Exceptions;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use Swoole\Coroutine\Channel;
use Throwable;

use function array_keys;
use function Hypervel\Coroutine\parallel;
use function usleep;

#[WithConfig('cache.default', 'redis')]
#[WithConfig('cache.prefix', 'hypervel-cache-')]
class MemoizedStoreTest extends TestCase
{
    use InteractsWithRedis;

    public function testItCanMemoizeWhenRetrievingSingleValue(): void
    {
        Cache::put('name', 'Tim', 60);

        $live = Cache::get('name');
        $memoized = Cache::memo()->get('name');
        $this->assertSame('Tim', $live);
        $this->assertSame('Tim', $memoized);

        Cache::put('name', 'Taylor', 60);

        $live = Cache::get('name');
        $memoized = Cache::memo()->get('name');
        $this->assertSame('Taylor', $live);
        $this->assertSame('Tim', $memoized);
    }

    public function testNullValuesAreMemoizedWhenRetrievingSingleValue(): void
    {
        $live = Cache::get('name');
        $memoized = Cache::memo()->get('name');
        $this->assertNull($live);
        $this->assertNull($memoized);

        Cache::put('name', 'Taylor', 60);

        $live = Cache::get('name');
        $memoized = Cache::memo()->get('name');
        $this->assertSame('Taylor', $live);
        $this->assertNull($memoized);
    }

    public function testItCanMemoizeWhenRetrievingMultipleValues(): void
    {
        Cache::put('name.0', 'Tim', 60);
        Cache::put('name.1', 'Taylor', 60);

        $live = Cache::getMultiple(['name.0', 'name.1']);
        $memoized = Cache::memo()->getMultiple(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $memoized);

        Cache::put('name.0', 'MacDonald', 60);
        Cache::put('name.1', 'Otwell', 60);

        $live = Cache::getMultiple(['name.0', 'name.1']);
        $memoized = Cache::memo()->getMultiple(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'MacDonald', 'name.1' => 'Otwell'], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $memoized);
    }

    public function testItUsesCorrectKeysForGetMultiple(): void
    {
        $data = [
            'a' => 'string-value',
            '1.1' => 'float-value',
            '1' => 'integer-value-as-string',
            2 => 'integer-value',
        ];
        Cache::putMany($data);

        $memoValue = Cache::memo()->many(['a', '1.1', '1', 2]);
        $cacheValue = Cache::many(['a', '1.1', '1', 2]);

        $this->assertSame([
            'a' => 'string-value',
            '1.1' => 'float-value',
            '1' => 'integer-value-as-string',
            2 => 'integer-value',
        ], $cacheValue);
        $this->assertSame($cacheValue, $memoValue);

        // ensure correct on the second memoized retrieval
        $memoValue = Cache::memo()->many(['a', '1.1', '1', 2]);

        $this->assertSame($cacheValue, $memoValue);
    }

    public function testItUsesCorrectKeysForGetMultipleWithEmptyPrefix(): void
    {
        Cache::setPrefix(null);

        $data = [
            '1' => 'one',
            0 => 'zero',
        ];
        Cache::putMany($data);

        $this->assertSame($data, Cache::memo()->many(array_keys($data)));
        // ensure correct on the second memoized retrieval
        $this->assertSame($data, Cache::memo()->many(array_keys($data)));
    }

    public function testNullValuesAreMemoizedWhenRetrievingMultipleValues(): void
    {
        $live = Cache::getMultiple(['name.0', 'name.1']);
        $memoized = Cache::memo()->getMultiple(['name.0', 'name.1']);
        $this->assertSame(['name.0' => null, 'name.1' => null], $live);
        $this->assertSame(['name.0' => null, 'name.1' => null], $memoized);

        Cache::put('name.0', 'MacDonald', 60);
        Cache::put('name.1', 'Otwell', 60);

        $live = Cache::getMultiple(['name.0', 'name.1']);
        $memoized = Cache::memo()->getMultiple(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'MacDonald', 'name.1' => 'Otwell'], $live);
        $this->assertSame(['name.0' => null, 'name.1' => null], $memoized);
    }

    public function testItCanRetrieveAlreadyMemoizedAndNotYetMemoizedValuesWhenRetrievingMultipleValues(): void
    {
        Cache::put('name.0', 'Tim', 60);
        Cache::put('name.1', 'Taylor', 60);

        $live = Cache::get('name.0');
        $memoized = Cache::memo()->get('name.0');
        $this->assertSame('Tim', $live);
        $this->assertSame('Tim', $memoized);

        Cache::put('name.0', 'MacDonald', 60);
        Cache::put('name.1', 'Otwell', 60);

        $live = Cache::getMultiple(['name.0', 'name.1']);
        $memoized = Cache::memo()->getMultiple(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'MacDonald', 'name.1' => 'Otwell'], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Otwell'], $memoized);
    }

    public function testPutForgetsMemoizedValue(): void
    {
        Cache::put(['name.0' => 'Tim', 'name.1' => 'Taylor'], 60);

        $live = Cache::get(['name.0', 'name.1']);
        $memoized = Cache::memo()->get(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $memoized);

        Cache::memo()->put('name.0', 'MacDonald');
        Cache::memo()->put('name.1', 'Otwell');

        $live = Cache::get(['name.0', 'name.1']);
        $memoized = Cache::memo()->get(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'MacDonald', 'name.1' => 'Otwell'], $live);
        $this->assertSame(['name.0' => 'MacDonald', 'name.1' => 'Otwell'], $memoized);
    }

    public function testPutManyForgetsMemoizedValue(): void
    {
        Cache::memo()->put(['name.0' => 'Tim', 'name.1' => 'Taylor'], 60);

        $live = Cache::get(['name.0', 'name.1']);
        $memoized = Cache::memo()->get(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $memoized);

        Cache::memo()->put(['name.0' => 'MacDonald'], 60);

        $live = Cache::get(['name.0', 'name.1']);
        $memoized = Cache::memo()->get(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'MacDonald', 'name.1' => 'Taylor'], $live);
        $this->assertSame(['name.0' => 'MacDonald', 'name.1' => 'Taylor'], $memoized);
    }

    public function testIncrementForgetsMemoizedValue(): void
    {
        Cache::put('count', 1, 60);

        $live = Cache::get('count');
        $memoized = Cache::memo()->get('count');
        $this->assertSame('1', $live);
        $this->assertSame('1', $memoized);

        Cache::memo()->increment('count');

        $live = Cache::get('count');
        $memoized = Cache::memo()->get('count');
        $this->assertSame('2', $live);
        $this->assertSame('2', $memoized);
    }

    public function testDecrementForgetsMemoizedValue(): void
    {
        Cache::put('count', 1, 60);

        $live = Cache::get('count');
        $memoized = Cache::memo()->get('count');
        $this->assertSame('1', $live);
        $this->assertSame('1', $memoized);

        Cache::memo()->decrement('count');

        $live = Cache::get('count');
        $memoized = Cache::memo()->get('count');
        $this->assertSame('0', $live);
        $this->assertSame('0', $memoized);
    }

    public function testForeverForgetsMemoizedValue(): void
    {
        Cache::put('name', 'Tim', 60);

        $live = Cache::get('name');
        $memoized = Cache::memo()->get('name');
        $this->assertSame('Tim', $live);
        $this->assertSame('Tim', $memoized);

        Cache::memo()->forever('name', 'Taylor');

        $live = Cache::get('name');
        $memoized = Cache::memo()->get('name');
        $this->assertSame('Taylor', $live);
        $this->assertSame('Taylor', $memoized);
    }

    public function testForgetForgetsMemoizedValue(): void
    {
        Cache::put('name', 'Tim', 60);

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

    public function testFlushForgetsMemoizedValue(): void
    {
        Cache::put(['name.0' => 'Tim', 'name.1' => 'Taylor'], 60);

        $live = Cache::get(['name.0', 'name.1']);
        $memoized = Cache::memo()->get(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $memoized);

        Cache::memo()->flush();

        $live = Cache::get(['name.0', 'name.1']);
        $memoized = Cache::memo()->get(['name.0', 'name.1']);
        $this->assertSame(['name.0' => null, 'name.1' => null], $live);
        $this->assertSame(['name.0' => null, 'name.1' => null], $memoized);
    }

    public function testMemoizedDriverUsesUnderlyingDriversPrefix(): void
    {
        $this->assertSame('hypervel-cache-', Cache::memo()->getPrefix());

        Cache::driver('redis')->setPrefix('foo');

        $this->assertSame('foo', Cache::memo()->getPrefix());
    }

    public function testMemoizedKeysArePrefixed(): void
    {
        $redis = Cache::store('redis');

        $redis->setPrefix('aaaa');
        $redis->put('name', 'Tim', 60);
        $redis->setPrefix('zzzz');
        $redis->put('name', 'Taylor', 60);

        $redis->setPrefix('aaaa');
        $value = Cache::memo('redis')->get('name');
        $this->assertSame('Tim', $value);

        $redis->setPrefix('zzzz');
        $value = Cache::memo('redis')->get('name');
        $this->assertSame('Taylor', $value);
    }

    public function testItDispatchesDecoratedDriverEventsOnly(): void
    {
        $redis = Cache::driver('redis');
        $events = [];
        $collect = function (CacheEvent $event) use (&$events) {
            $events[] = $event;
        };

        foreach ([RetrievingKey::class, RetrievingManyKeys::class, CacheMissed::class, WritingKey::class, KeyWritten::class, ForgettingKey::class, KeyForgotten::class] as $eventClass) {
            Event::listen($eventClass, $collect);
        }

        Cache::memo('redis')->get('name');
        $this->assertCount(2, $events);
        $this->assertInstanceOf(RetrievingKey::class, $events[0]);
        $this->assertSame('redis', $events[0]->storeName);
        $this->assertSame('name', $events[0]->key);
        $this->assertInstanceOf(CacheMissed::class, $events[1]);
        $this->assertSame('redis', $events[1]->storeName);
        $this->assertSame('name', $events[1]->key);
        Cache::memo('redis')->get('name');
        $this->assertCount(2, $events);

        Cache::memo('redis')->many(['name']);
        $this->assertCount(2, $events);

        Cache::memo('redis')->many(['name.0', 'name.1']);
        $this->assertCount(5, $events);
        $this->assertInstanceOf(RetrievingManyKeys::class, $events[2]);
        $this->assertSame('redis', $events[2]->storeName);
        $this->assertSame(['name.0', 'name.1'], $events[2]->keys);
        $this->assertInstanceOf(CacheMissed::class, $events[3]);
        $this->assertSame('redis', $events[3]->storeName);
        $this->assertSame('name.0', $events[3]->key);
        $this->assertInstanceOf(CacheMissed::class, $events[4]);
        $this->assertSame('redis', $events[4]->storeName);
        $this->assertSame('name.1', $events[4]->key);

        Cache::memo('redis')->many(['name.0', 'name.1']);
        $this->assertCount(5, $events);

        Cache::memo('redis')->put('name', 'Tim', 1);
        $this->assertCount(7, $events);
        $this->assertInstanceOf(WritingKey::class, $events[5]);
        $this->assertSame('redis', $events[5]->storeName);
        $this->assertSame('name', $events[5]->key);
        $this->assertInstanceOf(KeyWritten::class, $events[6]);
        $this->assertSame('redis', $events[6]->storeName);
        $this->assertSame('name', $events[6]->key);

        Cache::memo('redis')->putMany(['name.0' => 'Tim', 'name.1' => 'Taylor']);
        $this->assertCount(11, $events);
        $this->assertInstanceOf(WritingKey::class, $events[7]);
        $this->assertSame('redis', $events[7]->storeName);
        $this->assertSame('name.0', $events[7]->key);
        $this->assertInstanceOf(KeyWritten::class, $events[8]);
        $this->assertSame('redis', $events[8]->storeName);
        $this->assertSame('name.0', $events[8]->key);
        $this->assertInstanceOf(WritingKey::class, $events[9]);
        $this->assertSame('redis', $events[9]->storeName);
        $this->assertSame('name.1', $events[9]->key);
        $this->assertInstanceOf(KeyWritten::class, $events[10]);
        $this->assertSame('redis', $events[10]->storeName);
        $this->assertSame('name.1', $events[10]->key);

        Cache::memo('redis')->increment('count');
        $this->assertCount(11, $events);

        Cache::memo('redis')->decrement('count');
        $this->assertCount(11, $events);

        Cache::memo('redis')->forever('name', 'Taylor');
        $this->assertCount(13, $events);
        $this->assertInstanceOf(WritingKey::class, $events[11]);
        $this->assertSame('redis', $events[11]->storeName);
        $this->assertSame('name', $events[11]->key);
        $this->assertInstanceOf(KeyWritten::class, $events[12]);
        $this->assertSame('redis', $events[12]->storeName);
        $this->assertSame('name', $events[12]->key);

        Cache::memo('redis')->forget('name');
        $this->assertCount(15, $events);
        $this->assertInstanceOf(ForgettingKey::class, $events[13]);
        $this->assertSame('redis', $events[13]->storeName);
        $this->assertSame('name', $events[13]->key);
        $this->assertInstanceOf(KeyForgotten::class, $events[14]);
        $this->assertSame('redis', $events[14]->storeName);
        $this->assertSame('name', $events[14]->key);

        Cache::memo('redis')->flush();
        $this->assertCount(15, $events);
    }

    public function testMemoizedCacheResetsAcrossCoroutineBoundary(): void
    {
        Cache::put('name', 'Tim', 60);

        [$firstCoroutineMemoized] = parallel([
            fn () => Cache::memo()->get('name'),
        ]);

        Cache::put('name', 'Taylor', 60);

        [$secondCoroutineMemoized] = parallel([
            fn () => Cache::memo()->get('name'),
        ]);

        $this->assertSame('Tim', $firstCoroutineMemoized);
        $this->assertSame('Taylor', $secondCoroutineMemoized);
    }

    public function testMemoizedCacheIsIsolatedBetweenConcurrentCoroutines(): void
    {
        $firstCoroutineMemoized = new Channel(1);

        Cache::put('name', 'Tim', 60);
        Cache::tags(['people'])->put('name', 'Tim', 60);

        [$firstCoroutine, $secondCoroutine] = parallel([
            function () use ($firstCoroutineMemoized): array {
                $first = [Cache::memo()->get('name'), Cache::memo()->tags(['people'])->get('name')];
                $firstCoroutineMemoized->push(true);

                usleep(10000);

                return [$first, [Cache::memo()->get('name'), Cache::memo()->tags(['people'])->get('name')]];
            },
            function () use ($firstCoroutineMemoized): array {
                $firstCoroutineMemoized->pop();

                Cache::put('name', 'Taylor', 60);
                Cache::tags(['people'])->put('name', 'Taylor', 60);

                return [Cache::memo()->get('name'), Cache::memo()->tags(['people'])->get('name')];
            },
        ]);

        $this->assertSame([['Tim', 'Tim'], ['Tim', 'Tim']], $firstCoroutine);
        $this->assertSame(['Taylor', 'Taylor'], $secondCoroutine);
        $this->assertSame('Taylor', Cache::get('name'));
        $this->assertSame('Taylor', Cache::tags(['people'])->get('name'));
    }

    public function testItThrowsWhenUnderlyingStoreDoesNotSupportLocks(): void
    {
        $this->freezeTime();
        $exceptions = [];
        Exceptions::reportable(function (Throwable $e) use (&$exceptions) {
            $exceptions[] = $e;
        });
        Config::set('cache.stores.no-lock', ['driver' => 'no-lock']);
        Cache::extend('no-lock', fn () => Cache::repository(new class implements Store {
            public function get(string $key): mixed
            {
                return Cache::get($key);
            }

            public function many(array $keys): array
            {
                return Cache::many($keys);
            }

            public function put(string $key, mixed $value, int $seconds): bool
            {
                return Cache::put($key, $value, $seconds);
            }

            public function putMany(array $values, int $seconds): bool
            {
                return Cache::putMany($values, $seconds);
            }

            public function increment(string $key, int $value = 1): bool|int
            {
                return Cache::increment($key, $value);
            }

            public function decrement(string $key, int $value = 1): bool|int
            {
                return Cache::decrement($key, $value);
            }

            public function forever(string $key, mixed $value): bool
            {
                return Cache::forever($key, $value);
            }

            public function forget(string $key): bool
            {
                return Cache::forget($key);
            }

            public function touch(string $key, int $seconds): bool
            {
                return Cache::touch($key, $seconds);
            }

            public function flush(): bool
            {
                return Cache::flush();
            }

            public function getPrefix(): string
            {
                return Cache::getPrefix();
            }
        }));
        Cache::flexible('key', [10, 20], 'value-1');

        $this->travel(11)->seconds();
        Cache::memo('no-lock')->flexible('key', [10, 20], 'value-2');
        defer()->invoke();
        $value = Cache::get('key');

        $this->assertCount(1, $exceptions);
        $this->assertInstanceOf(BadMethodCallException::class, $exceptions[0]);
        $this->assertSame('This cache store does not support locks.', $exceptions[0]->getMessage());
    }

    public function testItSupportsWithFlexible(): void
    {
        $this->freezeTime();
        Cache::flexible('key', [10, 20], 'value-1');

        $this->travel(11)->seconds();
        Cache::memo()->flexible('key', [10, 20], 'value-2');
        defer()->invoke();
        $value = Cache::get('key');

        $this->assertSame('value-2', $value);
    }

    public function testFlexibleRechecksMemoizedMarkerAgainstBackingStore(): void
    {
        $this->freezeTime();
        $markerKey = Repository::FLEXIBLE_CREATED_KEY_PREFIX . 'key';
        Cache::flexible('key', [10, 20], 'value-1');

        $this->travel(11)->seconds();

        $callbackInvocations = 0;
        $this->assertSame('value-1', Cache::memo()->flexible('key', [10, 20], function () use (&$callbackInvocations): string {
            ++$callbackInvocations;

            return 'value-2';
        }));

        Cache::put($markerKey, Cache::get($markerKey) + 1, 20);
        defer()->invoke();

        $this->assertSame(0, $callbackInvocations);
        $this->assertSame('value-1', Cache::get('key'));
    }

    public function testItSupportsRestoreLock(): void
    {
        $owner = Cache::lock('foo', 10)->owner();

        $restoredLock = Cache::memo()->restoreLock('foo', $owner);

        $this->assertSame($owner, $restoredLock->owner());
    }

    public function testNullSentinelRoundTripsThroughMemoizedStoreIntegration(): void
    {
        $count = 0;
        $result1 = Cache::memo()->rememberNullable('k', 60, function () use (&$count) {
            ++$count;
            return null;
        });
        $result2 = Cache::memo()->rememberNullable('k', 60, function () use (&$count) {
            ++$count;
            return null;
        });

        $this->assertNull($result1);
        $this->assertNull($result2);
        $this->assertSame(1, $count, 'Callback runs once — sentinel is served from memo on the second call');

        // Raw inner-store access confirms the sentinel landed in the underlying store.
        $this->assertSame(NullSentinel::VALUE, Cache::getStore()->get('k'));
    }

    public function testPlainRememberTreatsCachedSentinelAsHitThroughRealMemoizedStack(): void
    {
        Cache::memo()->rememberNullable('k', 60, fn () => null);

        // Plain remember on the sentinel-stored key via the memoized stack: without
        // RawReadable on MemoizedStore, the inner Repository would unwrap the sentinel
        // early and this remember() would loop forever.
        $invoked = false;
        $result = Cache::memo()->remember('k', 60, function () use (&$invoked) {
            $invoked = true;
            return 'should-not-run';
        });

        $this->assertNull($result);
        $this->assertFalse($invoked);
    }

    public function testPlainFlexibleTreatsCachedSentinelAsHitThroughRealMemoizedStack(): void
    {
        Cache::memo()->flexibleNullable('k', [60, 120], fn () => null);

        // Plain flexible() reads via manyRaw() — must see the sentinel across the memo
        // layer and return null without re-running or triggering a background refresh.
        $invoked = false;
        $result = Cache::memo()->flexible('k', [60, 120], function () use (&$invoked) {
            $invoked = true;
            return 'should-not-run';
        });

        $this->assertNull($result);
        $this->assertFalse($invoked);
    }
}
