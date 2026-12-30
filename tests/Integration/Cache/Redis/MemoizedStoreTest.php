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
use Hypervel\Cache\Repository;
use Hypervel\Cache\StoredValue;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use Swoole\Coroutine\Channel;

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

        $live = Cache::getMany(['name.0', 'name.1']);
        $memoized = Cache::memo()->getMany(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $memoized);

        Cache::put('name.0', 'MacDonald', 60);
        Cache::put('name.1', 'Otwell', 60);

        $live = Cache::getMany(['name.0', 'name.1']);
        $memoized = Cache::memo()->getMany(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'MacDonald', 'name.1' => 'Otwell'], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $memoized);
    }

    public function testItUsesCorrectKeysForGetMany(): void
    {
        $data = [
            'a' => 'string-value',
            '1.1' => 'float-value',
            '1' => 'integer-value-as-string',
            2 => 'integer-value',
        ];
        Cache::putMany($data, ttl: null);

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

    public function testItUsesCorrectKeysForGetManyWithEmptyPrefix(): void
    {
        Cache::getStore()->setPrefix(null);

        $data = [
            '1' => 'one',
            0 => 'zero',
        ];
        Cache::putMany($data, ttl: null);

        $this->assertSame($data, Cache::memo()->many(array_keys($data)));
        // ensure correct on the second memoized retrieval
        $this->assertSame($data, Cache::memo()->many(array_keys($data)));
    }

    public function testNullValuesAreMemoizedWhenRetrievingMultipleValues(): void
    {
        $live = Cache::getMany(['name.0', 'name.1']);
        $memoized = Cache::memo()->getMany(['name.0', 'name.1']);
        $this->assertSame(['name.0' => null, 'name.1' => null], $live);
        $this->assertSame(['name.0' => null, 'name.1' => null], $memoized);

        Cache::put('name.0', 'MacDonald', 60);
        Cache::put('name.1', 'Otwell', 60);

        $live = Cache::getMany(['name.0', 'name.1']);
        $memoized = Cache::memo()->getMany(['name.0', 'name.1']);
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

        $live = Cache::getMany(['name.0', 'name.1']);
        $memoized = Cache::memo()->getMany(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'MacDonald', 'name.1' => 'Otwell'], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Otwell'], $memoized);
    }

    public function testPutForgetsMemoizedValue(): void
    {
        Cache::putMany(['name.0' => 'Tim', 'name.1' => 'Taylor'], 60);

        $live = Cache::get(['name.0', 'name.1']);
        $memoized = Cache::memo()->get(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $memoized);

        Cache::memo()->put('name.0', 'MacDonald', ttl: null);
        Cache::memo()->put('name.1', 'Otwell', ttl: null);

        $live = Cache::get(['name.0', 'name.1']);
        $memoized = Cache::memo()->get(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'MacDonald', 'name.1' => 'Otwell'], $live);
        $this->assertSame(['name.0' => 'MacDonald', 'name.1' => 'Otwell'], $memoized);
    }

    public function testPutManyForgetsMemoizedValue(): void
    {
        Cache::memo()->putMany(['name.0' => 'Tim', 'name.1' => 'Taylor'], 60);

        $live = Cache::get(['name.0', 'name.1']);
        $memoized = Cache::memo()->get(['name.0', 'name.1']);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $live);
        $this->assertSame(['name.0' => 'Tim', 'name.1' => 'Taylor'], $memoized);

        Cache::memo()->putMany(['name.0' => 'MacDonald'], 60);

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

        Cache::memo()->put('name', 'Taylor', ttl: null);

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
        Cache::putMany(['name.0' => 'Tim', 'name.1' => 'Taylor'], 60);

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
        $this->assertSame('hypervel-cache-', Cache::memo()->getStore()->getPrefix());

        Cache::store('redis')->getStore()->setPrefix('foo');

        $this->assertSame('foo', Cache::memo()->getStore()->getPrefix());
    }

    public function testMemoizedKeysArePrefixed(): void
    {
        $redis = Cache::store('redis');

        $redis->getStore()->setPrefix('aaaa');
        $redis->put('name', 'Tim', 60);
        $redis->getStore()->setPrefix('zzzz');
        $redis->put('name', 'Taylor', 60);

        $redis->getStore()->setPrefix('aaaa');
        $value = Cache::memo('redis')->get('name');
        $this->assertSame('Tim', $value);

        $redis->getStore()->setPrefix('zzzz');
        $value = Cache::memo('redis')->get('name');
        $this->assertSame('Taylor', $value);
    }

    public function testItDispatchesDecoratedDriverEventsOnly(): void
    {
        $redis = Cache::store('redis');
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

        Cache::memo('redis')->putMany(['name.0' => 'Tim', 'name.1' => 'Taylor'], ttl: null);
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

        Cache::memo('redis')->put('name', 'Taylor', ttl: null);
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
        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('This cache store does not support locks.');

        Cache::memo('session')->staleWhileRevalidate('key', 10, 20, 5, fn () => $this->fail());
    }

    public function testMemoizedReadsSupportStaleWhileRevalidate(): void
    {
        $this->freezeTime();
        Cache::staleWhileRevalidate('key', 10, 20, 5, static fn () => 'value-1');

        $this->travel(11)->seconds();
        Cache::memo()->staleWhileRevalidate('key', 10, 20, 5, static fn () => 'value-2');
        defer()->invoke();
        $value = Cache::get('key');

        $this->assertSame('value-2', $value);
    }

    public function testRefreshRechecksMemoizedEntryAgainstBackingStore(): void
    {
        $this->freezeTime();
        Cache::staleWhileRevalidate('key', 10, 20, 5, static fn () => 'value-1');

        $this->travel(11)->seconds();

        $callbackInvocations = 0;
        $this->assertSame('value-1', Cache::memo()->staleWhileRevalidate('key', 10, 20, 5, function () use (&$callbackInvocations): string {
            ++$callbackInvocations;

            return 'value-2';
        }));

        Cache::put('key', 'replacement', 20);
        defer()->invoke();

        $this->assertSame(0, $callbackInvocations);
        $this->assertSame('replacement', Cache::get('key'));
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
        $this->assertSame(StoredValue::NULL_SENTINEL, Cache::getStore()->get('k'));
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

    public function testPlainStaleWhileRevalidateTreatsCachedNullAsHitThroughRealMemoizedStack(): void
    {
        Cache::memo()->staleWhileRevalidateNullable('k', 60, 120, 5, fn () => null);

        $invoked = false;
        $result = Cache::memo()->staleWhileRevalidate('k', 60, 120, 5, function () use (&$invoked) {
            $invoked = true;
            return 'should-not-run';
        });

        $this->assertNull($result);
        $this->assertFalse($invoked);
    }
}
