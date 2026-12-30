<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use __PHP_Incomplete_Class;
use ArgumentCountError;
use ArrayIterator;
use BadMethodCallException;
use DateInterval;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Events\CacheHit;
use Hypervel\Cache\Events\CacheMissed;
use Hypervel\Cache\Events\KeyRetrievalFailed;
use Hypervel\Cache\Events\KeyWritten;
use Hypervel\Cache\Events\ManyKeysRetrievalFailed;
use Hypervel\Cache\Events\RetrievingKey;
use Hypervel\Cache\Events\RetrievingManyKeys;
use Hypervel\Cache\Events\WritingKey;
use Hypervel\Cache\Exceptions\NotSupportedException;
use Hypervel\Cache\FileStore;
use Hypervel\Cache\Lock;
use Hypervel\Cache\RedisStore;
use Hypervel\Cache\Repository;
use Hypervel\Cache\StackStore;
use Hypervel\Cache\StoredValue;
use Hypervel\Cache\TaggableStore;
use Hypervel\Cache\TaggedCache;
use Hypervel\Container\Container;
use Hypervel\Contracts\Cache\AuthoritativeRawReadable;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\LockTimeoutException;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Events\Dispatcher as EventDispatcher;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Stringable;
use Hypervel\Support\Testing\Fakes\EventFake;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function Hypervel\Support\defer;
use function in_array;
use function method_exists;
use function random_int;
use function range;
use function serialize;
use function sys_get_temp_dir;
use function unserialize;

class CacheRepositoryTest extends TestCase
{
    use VerifiesDoubles;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse(self::getTestDate()));
    }

    public function testGetReturnsValueFromCache(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns('bar');
        $this->assertSame('bar', $repo->get('foo'));
    }

    public function testAuthoritativeRawReadUsesItemKeyAndPreservesSentinelEvents(): void
    {
        $store = Double::for(Store::class, AuthoritativeRawReadable::class)->strict();
        $store->expects('getAuthoritativeRaw')->with('prefix:foo')->returns(StoredValue::NULL_SENTINEL);

        $repository = new class($store) extends Repository {
            protected function itemKey(string $key): string
            {
                return 'prefix:' . $key;
            }
        };

        $events = [];
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->allows('hasListeners')->returns(true);
        $dispatcher->allows('dispatch')->resolves(function ($event) use (&$events): void {
            $events[] = $event;
        });
        $repository->setEventDispatcher($dispatcher);

        $this->assertSame(StoredValue::NULL_SENTINEL, $repository->getAuthoritativeRaw(TestCacheKey::Foo));
        $this->assertCount(2, $events);
        $this->assertInstanceOf(RetrievingKey::class, $events[0]);
        $this->assertSame('foo', $events[0]->key);
        $this->assertInstanceOf(CacheHit::class, $events[1]);
        $this->assertNull($events[1]->value);
    }

    public function testAuthoritativeRawReadDispatchesRetrievalFailure(): void
    {
        $failure = new RuntimeException('read failed');
        $store = Double::for(Store::class, AuthoritativeRawReadable::class)->strict();
        $store->expects('getAuthoritativeRaw')->with('foo')->throws($failure);

        $repository = new Repository($store);
        $events = [];
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->allows('hasListeners')->returns(true);
        $dispatcher->allows('dispatch')->resolves(function ($event) use (&$events): void {
            $events[] = $event;
        });
        $repository->setEventDispatcher($dispatcher);

        try {
            $repository->getAuthoritativeRaw('foo');
            $this->fail('Expected the authoritative read to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertCount(2, $events);
        $this->assertInstanceOf(RetrievingKey::class, $events[0]);
        $this->assertInstanceOf(KeyRetrievalFailed::class, $events[1]);
        $this->assertSame($failure, $events[1]->exception);
    }

    public function testAuthoritativeRawReadPreservesCancellation(): void
    {
        $cancellation = new CanceledException('read canceled');
        $store = Double::for(Store::class, AuthoritativeRawReadable::class)->strict();
        $store->expects('getAuthoritativeRaw')->with('foo')->throws($cancellation);

        $repository = new Repository($store);

        try {
            $repository->getAuthoritativeRaw('foo');
            $this->fail('Expected the authoritative read to be canceled.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testGetReturnsMultipleValuesFromCacheWhenGivenAnArray(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('many')->with(['foo', 'bar'])->returns(['foo' => 'bar', 'bar' => 'baz']);
        $this->assertEquals(['foo' => 'bar', 'bar' => 'baz'], $repo->get(['foo', 'bar']));
    }

    public function testGetReturnsMultipleValuesFromCacheWhenGivenAnArrayWithDefaultValues(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('many')->with(['foo', 'bar'])->returns(['foo' => null, 'bar' => 'baz']);
        $this->assertEquals(['foo' => 'default', 'bar' => 'baz'], $repo->get(['foo' => 'default', 'bar']));
    }

    public function testGetReturnsMultipleValuesFromCacheWhenGivenAnArrayOfOneTwoThree(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('many')->with(['1', '2', '3'])->returns([1 => null, 2 => null, 3 => null]);
        $this->assertEquals([1 => null, 2 => null, 3 => null], $repo->get([1, 2, 3]));
    }

    public function testManyPropagatesTheOriginalDefaultCallbackError(): void
    {
        $cache = new Repository(new ArrayStore);
        $error = new ArgumentCountError('Unable to compute the default.');

        $this->expectExceptionObject($error);

        $cache->many(['missing' => static fn () => throw $error]);
    }

    public function testGetDoesNotUseRequestedKeysAsDefaultsForNumericKeys(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('many')->with(['foo', '02', 'bar', '0'])->returns(['foo' => null, '02' => null, 'bar' => null, '0' => null]);
        $repo->getStore()->expects('many')->with(['2', 'bar'])->returns(['2' => null, 'bar' => null]);

        $this->assertSame(
            ['foo' => 'default', '02' => 'zero-two', 'bar' => null, 0 => null],
            $repo->get(['foo' => 'default', '02' => 'zero-two', 'bar', '0'])
        );
        $this->assertSame([2 => null, 'bar' => null], $repo->get([1 => '2', 2 => 'bar']));
    }

    public function testDefaultValueIsReturned(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->times(2)->returns(null);
        $this->assertSame('bar', $repo->get('foo', 'bar'));
        $this->assertSame('baz', $repo->get('boom', function (): string {
            return 'baz';
        }));
    }

    public function testSettingDefaultCacheTime(): void
    {
        $repo = $this->getRepository();
        $repo->setDefaultCacheTime(10);
        $this->assertEquals(10, $repo->getDefaultCacheTime());
    }

    public function testHasMethod(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(null);
        $repo->getStore()->expects('get')->with('bar')->returns('bar');
        $repo->getStore()->expects('get')->with('baz')->returns(false);

        $this->assertTrue($repo->has('bar'));
        $this->assertFalse($repo->has('foo'));
        $this->assertTrue($repo->has('baz'));
    }

    #[TestWith([['foo', TestCacheKey::Bar], ['foo' => 'foo', 'bar' => 'bar'], true])]
    #[TestWith([['foo', 'baz'], ['foo' => 'foo', 'baz' => null], false])]
    #[TestWith([['foo' => false, 5 => TestCacheKey::Bar], ['foo' => false, 'bar' => 'bar'], true])]
    #[TestWith([[5 => 'foo', 9 => TestCacheKey::Bar], ['foo' => 'foo', 'bar' => 'bar'], true])]
    #[TestWith([['foo' => false], ['foo' => null], false])]
    #[TestWith([['foo' => false], ['foo' => StoredValue::NULL_SENTINEL], false])]
    public function testHasMethodWithArray(array $keys, array $values, bool $expected): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('many')->with(array_keys($values))->returns($values);

        $this->assertSame($expected, $repo->has($keys));
    }

    public function testMissingMethod(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(null);
        $repo->getStore()->expects('get')->with('bar')->returns('bar');

        $this->assertTrue($repo->missing('foo'));
        $this->assertFalse($repo->missing('bar'));
    }

    public function testPullDeletesStoredNullBeforeTheDefaultWritesAReplacement(): void
    {
        $store = new ArrayStore;
        $repository = new Repository($store);
        $repository->put('key', null, 60);

        $result = $repository->pull('key', function () use ($store, $repository): string {
            $this->assertArrayNotHasKey('key', $store->all());
            $repository->put('key', 'replacement', 60);

            return 'default';
        });

        $this->assertSame('default', $result);
        $this->assertSame('replacement', $repository->get('key'));
    }

    public function testRememberMethodCallsPutAndReturnsDefault(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->returns(null);
        $repo->getStore()->expects('put')->with('foo', 'bar', 10);
        $result = $repo->remember('foo', 10, function (): string {
            return 'bar';
        });
        $this->assertSame('bar', $result);

        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->times(2)->returns(null);
        $repo->getStore()->expects('put')->with('foo', 'bar', 602);
        $repo->getStore()->expects('put')->with('baz', 'qux', 598);
        $result = $repo->remember('foo', CarbonImmutable::now()->addMinutes(10)->addSeconds(2), function (): string {
            return 'bar';
        });
        $this->assertSame('bar', $result);
        $result = $repo->remember('baz', CarbonImmutable::now()->addMinutes(10)->subSeconds(2), function (): string {
            return 'qux';
        });
        $this->assertSame('qux', $result);

        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->returns(null);
        $repo->getStore()->expects('put')->with('foo', 'bar', 10);
        $result = $repo->remember('foo', function (string $value): int {
            $this->assertSame('bar', $value);

            return 10;
        }, fn (): string => 'bar');
        $this->assertSame('bar', $result);
    }

    public function testNullLoadersSkipExpirationAndLeaveNoStoredValues(): void
    {
        $store = new ArrayStore;
        $repository = new Repository($store);
        $load = fn () => null;

        $repository->remember('temporary', fn () => $this->fail('No value needs an expiration.'), $load);
        $repository->rememberForever('permanent', $load);
        $repository->staleWhileRevalidate('missing', 0, 60, 5, $load);

        $repository->put('plain', 'old', 60);
        $repository->staleWhileRevalidate('plain', 0, 60, 5, $load);

        $repository->staleWhileRevalidate('stale', 0, 60, 5, fn () => 'old');
        $repository->staleWhileRevalidate('stale', 0, 60, 5, $load);
        defer()->first()();

        $this->assertSame([], $store->all());
    }

    public function testRememberWithWarmthReturnsCachedValue(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns('bar');
        $repo->getStore()->expects('put')->never();

        $result = $repo->rememberWithWarmth('foo', 10, function () {
            $this->fail('The cache callback should not be called.');
        });

        $this->assertSame(['bar', true], $result);
    }

    public function testRememberWithWarmthCallsPutAndReturnsDefault(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(null);
        $repo->getStore()->expects('put')->with('foo', 'bar', 10);

        $result = $repo->rememberWithWarmth('foo', function (string &$value): int {
            $this->assertSame('bar', $value);
            $value = 'changed';

            return 10;
        }, fn (): string => 'bar');

        $this->assertSame(['bar', false], $result);
    }

    public function testRememberWithWarmthTreatsNullableSentinelAsWarm(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(StoredValue::NULL_SENTINEL);
        $repo->getStore()->expects('put')->never();

        $this->assertSame([null, true], $repo->rememberWithWarmth('foo', 10, function () {
            $this->fail('The cache callback should not be called.');
        }));
    }

    public function testRememberForeverMethodCallsForeverAndReturnsDefault(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->returns(null);
        $repo->getStore()->expects('forever')->with('foo', 'bar');
        $result = $repo->rememberForever('foo', function () {
            return 'bar';
        });
        $this->assertSame('bar', $result);
    }

    public function testGetReturnsIncompleteClassWhenNoHandlerRegistered(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(
            unserialize(serialize(new stdClass), ['allowed_classes' => false])
        );

        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $repo->get('foo'));
    }

    public function testGetCallsHandlerWithKeyAndClassForIncompleteClass(): void
    {
        $handled = [];

        Repository::handleUnserializableClassUsing(function ($key, $class) use (&$handled): void {
            $handled[] = [$key, $class];
        });

        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(
            unserialize(serialize(new stdClass), ['allowed_classes' => false])
        );

        $repo->get('foo');

        $this->assertSame([['foo', 'stdClass']], $handled);
    }

    public function testAuthoritativeRawReadFallsBackToStoreAndHandlesIncompleteClass(): void
    {
        $handled = [];
        $incomplete = unserialize(serialize(new stdClass), ['allowed_classes' => false]);

        Repository::handleUnserializableClassUsing(function ($key, $class) use (&$handled): void {
            $handled[] = [$key, $class];
        });

        $store = Double::for(Store::class)->strict();
        $store->expects('get')->with('prefix:foo')->returns($incomplete);

        $repository = new class($store) extends Repository {
            protected function itemKey(string $key): string
            {
                return 'prefix:' . $key;
            }
        };

        $this->assertSame($incomplete, $repository->getAuthoritativeRaw('foo'));
        $this->assertSame([['foo', 'stdClass']], $handled);
    }

    public function testIncompleteClassHandlerAcceptsCallableAndCanBeCleared(): void
    {
        $handler = new class {
            public array $handled = [];

            public function handle(string $key, ?string $class): void
            {
                $this->handled[] = [$key, $class];
            }
        };

        Repository::handleUnserializableClassUsing([$handler, 'handle']);

        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->times(2)->with('foo')->returns(
            unserialize(serialize(new stdClass), ['allowed_classes' => false])
        );

        $repo->get('foo');

        Repository::handleUnserializableClassUsing(null);

        $repo->get('foo');

        $this->assertSame([['foo', 'stdClass']], $handler->handled);
    }

    public function testManyCallsHandlerForEachIncompleteClass(): void
    {
        $handled = [];

        Repository::handleUnserializableClassUsing(function ($key, $class) use (&$handled): void {
            $handled[] = [$key, $class];
        });

        $repo = $this->getRepository();
        $repo->getStore()->expects('many')->with(['foo', 'bar'])->returns([
            'foo' => unserialize(serialize(new stdClass), ['allowed_classes' => false]),
            'bar' => 'baz',
        ]);

        $repo->many(['foo', 'bar']);

        $this->assertSame([['foo', 'stdClass']], $handled);
    }

    public function testManyEmitsOneFailureWithoutPartialSuccessWhenIncompleteClassHandlerThrows(): void
    {
        $failure = new RuntimeException('Unable to handle cached class.');
        $handled = 0;
        Repository::handleUnserializableClassUsing(function () use (&$handled, $failure): void {
            if (++$handled === 2) {
                throw $failure;
            }
        });

        $incomplete = unserialize(serialize(new stdClass), ['allowed_classes' => false]);
        $repo = $this->getRepository();
        $repo->getStore()->expects('many')->with(['foo', 'bar'])->returns([
            'foo' => $incomplete,
            'bar' => $incomplete,
        ]);

        $captured = [];
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->returns(true);
        $events->allows('dispatch')->resolves(function ($event) use (&$captured): void {
            $captured[] = $event;
        });
        $repo->setEventDispatcher($events);

        try {
            $repo->many(['foo', 'bar']);
            $this->fail('Expected the incomplete class handler to throw.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertCount(2, $captured);
        $this->assertInstanceOf(RetrievingManyKeys::class, $captured[0]);
        $this->assertInstanceOf(ManyKeysRetrievalFailed::class, $captured[1]);
        $this->assertSame($failure, $captured[1]->exception);
        $this->assertEmpty(array_filter(
            $captured,
            fn ($event): bool => $event instanceof CacheHit || $event instanceof CacheMissed,
        ));
    }

    public function testRememberNullableStoresAndReturnsNonNullValue(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(null);
        $repo->getStore()->expects('put')->with('foo', 'bar', 10);

        $result = $repo->rememberNullable('foo', 10, fn () => 'bar');

        $this->assertSame('bar', $result);
    }

    public function testRememberNullableStoresSentinelWhenCallbackReturnsNull(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(null);
        $repo->getStore()->expects('put')->with('foo', StoredValue::NULL_SENTINEL, 10);

        $result = $repo->rememberNullable('foo', fn (null $value): int => 10, fn () => null);

        $this->assertNull($result);
    }

    public function testRememberNullableReturnsNullOnSentinelHitWithoutInvokingCallback(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(StoredValue::NULL_SENTINEL);
        $repo->getStore()->expects('put')->never();

        $invoked = false;
        $result = $repo->rememberNullable('foo', 10, function () use (&$invoked) {
            $invoked = true;
            return 'should-not-run';
        });

        $this->assertNull($result);
        $this->assertFalse($invoked);
    }

    public function testRememberNullableReturnsCachedValueOnHit(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns('cached');

        $result = $repo->rememberNullable('foo', 10, fn () => 'new');

        $this->assertSame('cached', $result);
    }

    public function testRememberForeverNullableStoresAndReturnsNonNullValue(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->returns(null);
        $repo->getStore()->expects('forever')->with('foo', 'bar');

        $result = $repo->rememberForeverNullable('foo', fn () => 'bar');

        $this->assertSame('bar', $result);
    }

    public function testRememberForeverNullableStoresSentinelWhenCallbackReturnsNull(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->returns(null);
        $repo->getStore()->expects('forever')->with('foo', StoredValue::NULL_SENTINEL);

        $result = $repo->rememberForeverNullable('foo', fn () => null);

        $this->assertNull($result);
    }

    public function testRememberForeverNullableReturnsNullOnSentinelHit(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->returns(StoredValue::NULL_SENTINEL);
        $repo->getStore()->expects('forever')->never();

        $result = $repo->rememberForeverNullable('foo', fn () => 'should-not-run');

        $this->assertNull($result);
    }

    public function testSearNullableDelegatesToRememberForeverNullable(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->returns(null);
        $repo->getStore()->expects('forever')->with('foo', StoredValue::NULL_SENTINEL);

        $result = $repo->searNullable('foo', fn () => null);

        $this->assertNull($result);
    }

    #[TestWith([null])]
    #[TestWith(['bar'])]
    public function testNullableRefreshableValueIsStoredAndReadOnFreshHits(?string $value): void
    {
        $repo = new Repository(new ArrayStore(serializesValues: true, serializableClasses: false));

        $this->assertSame($value, $repo->staleWhileRevalidateNullable('foo', 10, 20, 5, fn () => $value));
        $this->assertSame($value, $repo->staleWhileRevalidateNullable('foo', 10, 20, 5, fn () => $this->fail()));
        $this->assertSame([$value, true], $repo->rememberWithWarmth('foo', 20, fn () => $this->fail()));
        $this->assertSame($value ?? 'default', $repo->get('foo', 'default'));
        $this->assertSame(['foo' => $value ?? 'default'], $repo->many(['foo' => 'default']));
    }

    public function testRefreshableValuesPreserveIncompleteClassReporting(): void
    {
        $repo = new Repository(new ArrayStore(serializesValues: true, serializableClasses: false));
        $repo->staleWhileRevalidate('foo', 10, 20, 5, fn () => new stdClass);
        $handled = [];
        Repository::handleUnserializableClassUsing(function ($key, $class) use (&$handled): void {
            $handled[] = [$key, $class];
        });

        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $repo->staleWhileRevalidate('foo', 10, 20, 5, fn () => $this->fail()));
        $this->assertSame([['foo', stdClass::class]], $handled);
    }

    public function testOrdinaryArraysWithAMarkerKeyStayIntact(): void
    {
        $repo = new Repository(new ArrayStore);
        $plain = ['__hypervel_cache_swr' => true, 'value' => 'data'];
        $repo->put('plain', $plain, 20);

        $this->assertSame(['plain' => $plain], $repo->many(['plain']));
    }

    #[TestWith([-1, 10, 1])]
    #[TestWith([10, 10, 1])]
    #[TestWith([0, 10, 0])]
    public function testRefreshRejectsInvalidDurationsBeforeReading(int $freshFor, int $expireAfter, int $lockFor): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->getRepository()->staleWhileRevalidate('foo', $freshFor, $expireAfter, $lockFor, fn () => $this->fail());
    }

    public function testRefreshRechecksTheGenerationUnderTheRequestedLockLease(): void
    {
        $store = Double::for(Store::class, LockProvider::class, AuthoritativeRawReadable::class)->strict();
        $lock = Double::for(Lock::class)->strict();
        $entry = StoredValue::refreshable('stale');
        $store->expects('supportsLocks')->returns(true);
        $store->expects('get')->with('foo')->returns($entry);
        $store->expects('lock')->with('hypervel:cache:swr:lock:foo', 5, null)->returns($lock);
        $store->expects('getAuthoritativeRaw')->with('foo')->returns(['generation' => 'new'] + $entry);
        $lock->expects('get')->with(Argument::type('callable'))->resolves(fn ($callback) => $callback());

        $repository = new Repository($store);
        $this->assertSame('stale', $repository->staleWhileRevalidate('foo', 0, 20, 5, fn () => $this->fail()));
        defer()->first()();
    }

    public function testMixedUsageGetReturnsNullForCachedNullEntry(): void
    {
        $repo = new Repository(new ArrayStore(serializesValues: true));
        $repo->rememberNullable('k', 60, fn () => null);

        $this->assertNull($repo->get('k'));
    }

    public function testMixedUsageGetAppliesDefaultForCachedNullEntry(): void
    {
        $repo = new Repository(new ArrayStore(serializesValues: true));
        $repo->rememberNullable('k', 60, fn () => null);

        $this->assertSame('default', $repo->get('k', 'default'));
    }

    public function testMixedUsageManyReturnsNullForCachedNullEntry(): void
    {
        $repo = new Repository(new ArrayStore(serializesValues: true));
        $repo->rememberNullable('k', 60, fn () => null);

        $this->assertSame(['k' => null], $repo->many(['k']));
    }

    public function testMixedUsageHasReturnsFalseForCachedNullEntry(): void
    {
        $repo = new Repository(new ArrayStore(serializesValues: true));
        $repo->rememberNullable('k', 60, fn () => null);

        $this->assertFalse($repo->has('k'));
        $this->assertTrue($repo->missing('k'));
    }

    public function testMixedUsageHasConsistencyBetweenPutNullAndRememberNullable(): void
    {
        $repoA = new Repository(new ArrayStore(serializesValues: true));
        $repoA->put('k', null, 60);

        $repoB = new Repository(new ArrayStore(serializesValues: true));
        $repoB->rememberNullable('k', 60, fn () => null);

        $this->assertSame($repoA->has('k'), $repoB->has('k'));
        $this->assertFalse($repoA->has('k'));
        $this->assertFalse($repoB->has('k'));
    }

    public function testMixedUsagePlainRememberTreatsCachedSentinelAsHit(): void
    {
        $repo = new Repository(new ArrayStore(serializesValues: true));
        $repo->rememberNullable('k', 60, fn () => null);

        $invoked = false;
        $result = $repo->remember('k', 60, function () use (&$invoked) {
            $invoked = true;
            return 'should-not-run';
        });

        $this->assertNull($result);
        $this->assertFalse($invoked);
    }

    public function testMixedUsagePlainStaleWhileRevalidateTreatsCachedNullAsHit(): void
    {
        $repo = new Repository(new ArrayStore(serializesValues: true));
        $repo->staleWhileRevalidateNullable('k', 60, 120, 5, fn () => null);

        $invoked = false;
        $result = $repo->staleWhileRevalidate('k', 60, 120, 5, function () use (&$invoked) {
            $invoked = true;
            return 'should-not-run';
        });

        $this->assertNull($result);
        $this->assertFalse($invoked);
    }

    public function testNullSentinelRoundTripsThroughStoreWithDefaultSerializableClasses(): void
    {
        $repo = new Repository(new ArrayStore(serializesValues: true));

        $repo->rememberNullable('k', 60, fn () => null);

        $this->assertSame(StoredValue::NULL_SENTINEL, $repo->getStore()->get('k'));
        $this->assertNull($repo->get('k'));

        $invoked = false;
        $result = $repo->rememberNullable('k', 60, function () use (&$invoked) {
            $invoked = true;
            return 'should-not-run';
        });

        $this->assertNull($result);
        $this->assertFalse($invoked);
    }

    public function testNullSentinelRoundTripsThroughStoreWithNoAllowedClasses(): void
    {
        $repo = new Repository(new ArrayStore(serializesValues: true, serializableClasses: false));

        $repo->rememberNullable('k', 60, fn () => null);

        $this->assertSame(StoredValue::NULL_SENTINEL, $repo->getStore()->get('k'));
        $this->assertNull($repo->get('k'));

        $invoked = false;
        $result = $repo->rememberNullable('k', 60, function () use (&$invoked) {
            $invoked = true;
            return 'should-not-run';
        });

        $this->assertNull($result);
        $this->assertFalse($invoked);
    }

    public function testRememberNullableReRunsCallbackAfterTtlExpiry(): void
    {
        $repo = new Repository(new ArrayStore(serializesValues: true));

        $repo->rememberNullable('k', 60, fn () => null);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(61));

        $invoked = false;
        $result = $repo->rememberNullable('k', 60, function () use (&$invoked) {
            $invoked = true;
            return 'fresh';
        });

        $this->assertSame('fresh', $result);
        $this->assertTrue($invoked);
    }

    public function testPutOverwritesCachedNullSentinelWithRealValue(): void
    {
        $repo = new Repository(new ArrayStore(serializesValues: true));
        $repo->rememberNullable('k', 60, fn () => null);

        $repo->put('k', 'real', 60);

        $this->assertSame('real', $repo->get('k'));
        $this->assertTrue($repo->has('k'));

        $invoked = false;
        $result = $repo->rememberNullable('k', 60, function () use (&$invoked) {
            $invoked = true;
            return 'should-not-run';
        });

        $this->assertSame('real', $result);
        $this->assertFalse($invoked);
    }

    public function testForgetClearsSentinelAndNextRememberNullableReRunsCallback(): void
    {
        $repo = new Repository(new ArrayStore(serializesValues: true));
        $repo->rememberNullable('k', 60, fn () => null);

        $repo->forget('k');

        $invoked = false;
        $result = $repo->rememberNullable('k', 60, function () use (&$invoked) {
            $invoked = true;
            return 'fresh';
        });

        $this->assertSame('fresh', $result);
        $this->assertTrue($invoked);
    }

    public function testPuttingMultipleItemsInCache(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('putMany')->with(['foo' => 'bar', 'bar' => 'baz'], 1);
        $repo->put(['foo' => 'bar', 'bar' => 'baz'], 1);
    }

    public function testEmptyPutManyReturnsTrueWithoutStoreOrEvents(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('putMany')->never();
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->never();
        $events->expects('dispatch')->never();
        $repo->setEventDispatcher($events);

        $this->assertTrue($repo->putMany([], 60));
    }

    public function testSettingMultipleItemsInCacheArray(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('putMany')->with(['foo' => 'bar', 'bar' => 'baz'], 1)->returns(true);
        $result = $repo->setMultiple(['foo' => 'bar', 'bar' => 'baz'], 1);
        $this->assertTrue($result);
    }

    public function testSettingMultipleItemsInCacheIterator(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('putMany')->with(['foo' => 'bar', 'bar' => 'baz'], 1)->returns(true);
        $result = $repo->setMultiple(new ArrayIterator(['foo' => 'bar', 'bar' => 'baz']), 1);
        $this->assertTrue($result);
    }

    public function testPutWithNullTTLRemembersItemForever(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('forever')->with('foo', 'bar')->returns(true);
        $this->assertTrue($repo->put('foo', 'bar'));
    }

    public function testPutWithDatetimeInPastOrZeroSecondsRemovesOldItem(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('put')->never();
        $repo->getStore()->expects('forget')->times(2)->returns(true);
        $result = $repo->put('foo', 'bar', CarbonImmutable::now()->subMinutes(10));
        $this->assertTrue($result);
        $result = $repo->put('foo', 'bar', CarbonImmutable::now());
        $this->assertTrue($result);
    }

    public function testPutManyWithNullTTLRemembersItemsForever(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('forever')->with('foo', 'bar')->returns(true);
        $repo->getStore()->expects('forever')->with('bar', 'baz')->returns(true);
        $this->assertTrue($repo->putMany(['foo' => 'bar', 'bar' => 'baz']));
    }

    public function testAddWithStoreFailureReturnsFalse(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->returns(null);
        $repo->getStore()->expects('put')->returns(false);
        $this->assertFalse($repo->add('foo', 'bar', 60));
    }

    public function testCacheAddCallsRedisStoreAdd(): void
    {
        $store = Double::for(RedisStore::class)->strict();
        $store->expects('add')->with('k', 'v', 60)->returns(true);
        $repository = new Repository($store);
        $this->assertTrue($repository->add('k', 'v', 60));
    }

    public function testAddMethodCanAcceptDateIntervals(): void
    {
        $storeWithAdd = Double::for(RedisStore::class)->strict();
        $storeWithAdd->expects('add')->with('k', 'v', 61)->returns(true);
        $repository = new Repository($storeWithAdd);
        $this->assertTrue($repository->add('k', 'v', DateInterval::createFromDateString('61 seconds')));

        $storeWithoutAdd = Double::for(ArrayStore::class)->strict();
        $this->assertFalse(method_exists(ArrayStore::class, 'add'), 'This store should not have add method on it.');
        $storeWithoutAdd->expects('get')->with('k')->returns(null);
        $storeWithoutAdd->expects('put')->with('k', 'v', 60)->returns(true);
        $repository = new Repository($storeWithoutAdd);
        $this->assertTrue($repository->add('k', 'v', DateInterval::createFromDateString('60 seconds')));
    }

    public function testAddMethodCanAcceptDateTimeInterface(): void
    {
        $withAddStore = Double::for(RedisStore::class)->strict();
        $withAddStore->expects('add')->with('k', 'v', 61)->returns(true);
        $repository = new Repository($withAddStore);
        $this->assertTrue($repository->add('k', 'v', CarbonImmutable::now()->addSeconds(61)));

        $noAddStore = Double::for(ArrayStore::class)->strict();
        $this->assertFalse(method_exists(ArrayStore::class, 'add'), 'This store should not have add method on it.');
        $noAddStore->expects('get')->with('k')->returns(null);
        $noAddStore->expects('put')->with('k', 'v', 62)->returns(true);
        $repository = new Repository($noAddStore);
        $this->assertTrue($repository->add('k', 'v', CarbonImmutable::now()->addSeconds(62)));
    }

    public function testAddWithNullTTLRemembersItemForever(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(null);
        $repo->getStore()->expects('forever')->with('foo', 'bar')->returns(true);
        $this->assertTrue($repo->add('foo', 'bar'));
    }

    public function testAddTreatsACachedNullAsPresent(): void
    {
        $repository = new Repository(new ArrayStore);
        $repository->rememberNullable('foo', 60, fn (): null => null);

        $this->assertFalse($repository->add('foo', 'bar', 60));
        $this->assertFalse($repository->add('foo', 'bar'));
        $this->assertSame(StoredValue::NULL_SENTINEL, $repository->getRaw('foo'));
    }

    public function testAddWithDatetimeInPastOrZeroSecondsReturnsImmediately(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->never();
        $repo->getStore()->expects('put')->never();
        $result = $repo->add('foo', 'bar', CarbonImmutable::now()->subMinutes(10));
        $this->assertFalse($result);
        $result = $repo->add('foo', 'bar', CarbonImmutable::now());
        $this->assertFalse($result);
        $result = $repo->add('foo', 'bar', -1);
        $this->assertFalse($result);
    }

    public function testCounterFailuresAreReturnedWithoutCoercion(): void
    {
        $store = Double::for(Store::class)->strict();
        $store->expects('increment')->with('increment', 2)->returns(false);
        $store->expects('decrement')->with('decrement', 3)->returns(false);
        $repository = new Repository($store);

        $this->assertFalse($repository->increment('increment', 2));
        $this->assertFalse($repository->decrement('decrement', 3));
    }

    #[DataProvider('dataProviderTestGetSeconds')]
    public function testGetSeconds(DateInterval|DateTimeInterface|int $duration): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('put')->with($key = 'foo', $value = 'bar', 300);
        $repo->put($key, $value, $duration);
    }

    /**
     * Provide durations representing five minutes after the test date.
     */
    public static function dataProviderTestGetSeconds(): array
    {
        return [
            [CarbonImmutable::parse(self::getTestDate())->addMinutes(5)],
            [(new DateTime(self::getTestDate()))->modify('+5 minutes')],
            [(new DateTimeImmutable(self::getTestDate()))->modify('+5 minutes')],
            [new DateInterval('PT5M')],
            [300],
        ];
    }

    public function testGetSecondsCeilsSubSecondTtl(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('put')->with('foo', 'bar', 1);
        $repo->put('foo', 'bar', CarbonImmutable::parse(self::getTestDate())->addMilliseconds(400));
    }

    public function testRegisterMacroWithNonStaticCall(): void
    {
        $repo = $this->getRepository();
        $repo::macro(__CLASS__, function () {
            return 'Taylor';
        });
        $this->assertSame('Taylor', $repo->{__CLASS__}());
    }

    public function testForgettingCacheKey(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('forget')->with('a-key')->returns(true);
        $repo->forget('a-key');
    }

    public function testForgettingWithArray(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('forget')->with('foo')->returns(true);
        $repo->getStore()->expects('forget')->with('bar')->returns(false);

        $this->assertFalse($repo->forget(['foo', TestCacheKey::Bar]));
    }

    public function testRemovingCacheKey(): void
    {
        // Alias of Forget
        $repo = $this->getRepository();
        $repo->getStore()->expects('forget')->with('a-key')->returns(true);
        $repo->delete('a-key');
    }

    public function testSettingCache(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('put')->with($key = 'foo', $value = 'bar', 1)->returns(true);
        $result = $repo->set($key, $value, 1);
        $this->assertTrue($result);
    }

    public function testClearingWholeCache(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('flush')->returns(true);
        $repo->clear();
    }

    public function testGettingMultipleValuesFromCache(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('many')->with(['key1', 'key2', 'key3'])->returns([
            'key1' => StoredValue::refreshable('hit'),
            'key2' => null,
            'key3' => StoredValue::NULL_SENTINEL,
        ]);

        $keys = new ArrayIterator(['first' => 'key1', 'key2', 'key1', 'key3', 'key2']);
        $calls = 0;
        $values = $repo->getMultiple($keys, static function () use (&$calls): int {
            return ++$calls;
        });

        $this->assertSame(['key1' => 'hit', 'key2' => 1, 'key3' => 2], $values);
    }

    public function testRemovingMultipleKeys(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('forget')->with('a-key')->returns(true);
        $repo->getStore()->expects('forget')->with('a-second-key')->returns(true);

        $this->assertTrue($repo->deleteMultiple(['a-key', 'a-second-key']));
    }

    public function testRemovingMultipleKeysFailsIfOneFails(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('forget')->with('a-key')->returns(true);
        $repo->getStore()->expects('forget')->with('a-second-key')->returns(false);

        $this->assertFalse($repo->deleteMultiple(['a-key', 'a-second-key']));
    }

    public function testRemovingMultipleKeysSubmitsEachBatchBeforeReadingMoreKeys(): void
    {
        $store = new class extends ArrayStore {
            /**
             * @var list<list<string>>
             */
            public array $batches = [];

            public function forgetManyKeys(array $keys): array
            {
                $this->batches[] = $keys;

                return array_map(fn (string $key): bool => $key !== 'blocked' && $this->forget($key), $keys);
            }
        };
        $repository = new Repository($store);
        $repository->forever('foo', 'bar');

        $keys = (function () use ($store) {
            yield 'foo';
            yield 'blocked';
            yield from array_map(static fn (int $index): string => "missing-{$index}", range(1, 998));
            $this->assertCount(1, $store->batches);
            yield 'foo';
        })();

        $this->assertFalse($repository->deleteMultiple($keys));
        $this->assertSame([1000, 1], array_map(count(...), $store->batches));
        $this->assertSame(['foo'], $store->batches[1]);
    }

    public function testBulkWritesAndDeletesUseOnlyDeclaredPublicStoreMethods(): void
    {
        $store = new class extends ArrayStore {
            use Macroable;

            protected function forgetManyKeys(array $keys): array
            {
                throw new RuntimeException('The protected helper was called.');
            }
        };
        $repository = new Repository($store);

        $this->assertTrue($repository->putMany(['foo' => 'bar', 'fizz' => 'buzz']));
        $this->assertTrue($repository->deleteMultiple(['foo', 'fizz']));
        $this->assertSame(['foo' => null, 'fizz' => null], $repository->many(['foo', 'fizz']));
    }

    public function testAllTagsArePassedToTaggableStore(): void
    {
        $store = Double::for(ArrayStore::class)->strict();
        $repo = new Repository($store);

        $taggedCache = Double::for(TaggedCache::class)->strict();
        $taggedCache->expects('setDefaultCacheTime')->returns($taggedCache);
        $store->expects('tags')->with(['foo', 'bar', 'baz'])->returns($taggedCache);
        $repo->tags('foo', 'bar', 'baz');
    }

    public function testItThrowsExceptionWhenStoreDoesNotSupportTags(): void
    {
        $this->expectException(BadMethodCallException::class);

        $store = new FileStore(new Filesystem, '/usr');
        $this->assertFalse((new Repository($store))->supportsTags());
        (new Repository($store))->tags('foo');
    }

    public function testItThrowsExceptionWhenTaggableStoreReportsUnsupportedTags(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessageIsOrContains('Detailed tag support failure.');

        $store = Double::for(TaggableStore::class)->strict();
        $store->expects('supportsTags')->never();
        $store->expects('tags')->with(['foo'])->throws(
            new NotSupportedException('Detailed tag support failure.')
        );

        (new Repository($store))->tags('foo');
    }

    public function testTaggableStoreCompositionExceptionIsPreserved(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessageIsOrContains('must be a taggable store in any mode');

        (new Repository(new StackStore([new ArrayStore])))->tags('foo');
    }

    public function testTagMethodReturnsTaggedCache(): void
    {
        $store = (new Repository(new ArrayStore))->tags('foo');

        $this->assertInstanceOf(TaggedCache::class, $store);
    }

    public function testPossibleInputTypesToTags(): void
    {
        $repo = new Repository(new ArrayStore);

        $store = $repo->tags('foo');
        $this->assertEquals(['foo'], $store->getTags()->getNames());

        $store = $repo->tags(['foo!', 'Kangaroo']);
        $this->assertEquals(['foo!', 'Kangaroo'], $store->getTags()->getNames());

        $store = $repo->tags('r1', 'r2', 'r3');
        $this->assertEquals(['r1', 'r2', 'r3'], $store->getTags()->getNames());
    }

    public function testIntegerTagNamesMatchTheirStringFormsAndCanBeFlushed(): void
    {
        $repository = new Repository(new ArrayStore);

        $repository->tags(['users', 1])->put('foo', 'bar', 60);

        $this->assertSame('bar', $repository->tags(['users', '1'])->get('foo'));
        $this->assertTrue($repository->tags(['users', 1])->flush());
        $this->assertNull($repository->tags(['users', '1'])->get('foo'));
    }

    public function testEventDispatcherIsPassedToStoreFromRepository(): void
    {
        $repo = new Repository(new ArrayStore);
        $repo->setEventDispatcher(new EventDispatcher);

        $store = $repo->tags('foo');

        $this->assertSame($store->getEventDispatcher(), $repo->getEventDispatcher());
    }

    public function testDefaultCacheLifeTimeIsSetOnTaggableStore(): void
    {
        $repo = new Repository(new ArrayStore);
        $repo->setDefaultCacheTime(random_int(1, 100));

        $store = $repo->tags('foo');

        $this->assertSame($store->getDefaultCacheTime(), $repo->getDefaultCacheTime());
    }

    public function testFlushLocksDelegatesToStore(): void
    {
        $flushable = Double::for(RedisStore::class)->strict();
        $flushable->expects('supportsFlushingLocks')->returns(true);
        $flushable->expects('flushLocks')->returns(true);

        $repo = new Repository($flushable);

        $this->assertTrue($repo->flushLocks());
    }

    public function testTaggableRepositoriesSupportTags(): void
    {
        $taggable = new ArrayStore;
        $taggableRepo = new Repository($taggable);

        $this->assertTrue($taggableRepo->supportsTags());
    }

    public function testTaggableRepositoriesCanReportUnsupportedTags(): void
    {
        $taggable = Double::for(TaggableStore::class)->strict();
        $taggable->expects('supportsTags')->returns(false);
        $taggableRepo = new Repository($taggable);

        $this->assertFalse($taggableRepo->supportsTags());
    }

    public function testNonTaggableRepositoryDoesNotSupportTags(): void
    {
        $nonTaggable = new FileStore(new Filesystem, sys_get_temp_dir());
        $nonTaggableRepo = new Repository($nonTaggable);

        $this->assertFalse($nonTaggableRepo->supportsTags());
    }

    public function testFlushableLockRepositorySupportsFlushingLocks(): void
    {
        $flushable = Double::for(RedisStore::class)->strict();
        $flushable->expects('supportsFlushingLocks')->returns(true);
        $flushableRepo = new Repository($flushable);

        $this->assertTrue($flushableRepo->supportsFlushingLocks());
    }

    public function testFlushableLockRepositoryCanReportUnsupportedFlushingLocks(): void
    {
        $flushable = Double::for(RedisStore::class)->strict();
        $flushable->expects('supportsFlushingLocks')->returns(false);
        $flushableRepo = new Repository($flushable);

        $this->assertFalse($flushableRepo->supportsFlushingLocks());
    }

    public function testNonFlushableLockRepositoryDoesNotSupportFlushingLocks(): void
    {
        $nonFlushable = Double::for(Store::class)->strict();
        $nonFlushableRepo = new Repository($nonFlushable);

        $this->assertFalse($nonFlushableRepo->supportsFlushingLocks());
    }

    public function testItThrowsExceptionWhenStoreDoesNotSupportFlushingLocks(): void
    {
        $this->expectException(BadMethodCallException::class);

        $nonFlushable = Double::for(Store::class)->strict();
        $nonFlushableRepo = new Repository($nonFlushable);

        $nonFlushableRepo->flushLocks();
    }

    public function testTouchWithSecondsTtlCorrectlyProxiesToStore(): void
    {
        $key = 'key';
        $ttl = 60;

        $repo = $this->getRepository();
        $repo->getStore()->expects('touch')->with($key, $ttl)->returns(true);
        $this->assertTrue($repo->touch($key, $ttl));
    }

    public function testTouchWithDatetimeTtlCorrectlyProxiesToStore(): void
    {
        $key = 'key';
        $ttl = 60;

        Date::useCallable(static fn (CarbonImmutable $date): CarbonImmutable => $date->subMinutes(2)->setMicrosecond(500000));

        $repo = $this->getRepository();
        $repo->getStore()->expects('touch')->with($key, $ttl)->returns(true);
        $this->assertTrue($repo->touch($key, Date::now()->addSeconds($ttl)->subMicrosecond()));
    }

    public function testTouchWithDateIntervalTtlCorrectlyProxiesToStore(): void
    {
        $key = 'key';
        $ttl = 60;

        Date::useCallable(static fn (CarbonImmutable $date): CarbonImmutable => $date->subMinutes(2));

        $repo = $this->getRepository();
        $repo->getStore()->expects('touch')->with($key, $ttl)->returns(true);
        $this->assertTrue($repo->touch($key, DateInterval::createFromDateString("{$ttl} seconds")));
    }

    public function testTouchWithDatetimeInPastOrZeroSecondsRemovesOldItem(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('touch')->never();
        $repo->getStore()->expects('forget')->times(2)->with('key')->returns(true);

        $this->assertTrue($repo->touch('key', CarbonImmutable::now()->subMinute()));
        $this->assertTrue($repo->touch('key', 0));
    }

    public function testTouchWorksWithEnumKey(): void
    {
        $ttl = 60;

        $repo = $this->getRepository();
        $repo->getStore()->expects('touch')->with('foo', $ttl)->returns(true);
        $this->assertTrue($repo->touch(TestCacheKey::Foo, $ttl));
    }

    public function testAtomicExecutesCallbackAndReturnsResult(): void
    {
        $repo = new Repository(new ArrayStore);

        $result = $repo->withoutOverlapping('foo', function () {
            return 'bar';
        }, lockFor: 5);

        $this->assertSame('bar', $result);
    }

    public function testWithoutOverlappingRejectsPermanentLocks(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->getRepository()->withoutOverlapping('key', fn () => $this->fail(), lockFor: 0);
    }

    public function testAtomicPassesLockAndWaitSecondsToLock(): void
    {
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $repo = new Repository($store);
        $lock = Double::for(Lock::class)->strict();

        $store->expects('lock')->with('foo', 30, null)->returns($lock);
        $lock->expects('block')->with(15, Argument::type('callable'))->resolves(function ($seconds, $callback) {
            return $callback();
        });

        $result = $repo->withoutOverlapping('foo', function () {
            return 'bar';
        }, 30, 15);

        $this->assertSame('bar', $result);
    }

    public function testAtomicPassesOwnerToLock(): void
    {
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $repo = new Repository($store);
        $lock = Double::for(Lock::class)->strict();

        $store->expects('lock')->with('foo', 10, 'my-owner')->returns($lock);
        $lock->expects('block')->with(10, Argument::type('callable'))->resolves(function ($seconds, $callback) {
            return $callback();
        });

        $result = $repo->withoutOverlapping('foo', function () {
            return 'bar';
        }, 10, 10, 'my-owner');

        $this->assertSame('bar', $result);
    }

    public function testAtomicThrowsOnLockTimeout(): void
    {
        $repo = new Repository(new ArrayStore);

        $repo->getStore()->lock('foo', 10)->acquire();

        $called = false;

        try {
            $repo->withoutOverlapping('foo', function () use (&$called) {
                $called = true;
            }, 10, 0);

            $this->fail('Expected LockTimeoutException was not thrown.');
        } catch (LockTimeoutException) {
            $this->assertFalse($called);
        }
    }

    public function testTaggedCacheWorksWithEnumKey(): void
    {
        $cache = (new Repository(new ArrayStore))->tags('test-tag');

        $cache->put(TestCacheKey::Foo, 5);
        $this->assertSame(6, $cache->increment(TestCacheKey::Foo));
        $this->assertSame(5, $cache->decrement(TestCacheKey::Foo));
    }

    public function testPutManyHandlesIntegerArrayKeys(): void
    {
        $repo = new Repository(new ArrayStore);

        // Null TTL path (putManyForever)
        $repo->putMany([2 => 'integer-value', 'a' => 'string-value']);

        $this->assertSame('integer-value', $repo->get('2'));
        $this->assertSame('string-value', $repo->get('a'));

        // Finite TTL path (store->putMany via RetrievesMultipleKeys)
        $repo->putMany([3 => 'another-int', 'b' => 'another-string'], 60);

        $this->assertSame('another-int', $repo->get('3'));
        $this->assertSame('another-string', $repo->get('b'));
    }

    public function testTaggedPutManyHandlesIntegerArrayKeys(): void
    {
        $repo = (new Repository(new ArrayStore))->tags('test-tag');

        $repo->putMany([2 => 'integer-value', 'a' => 'string-value']);

        $this->assertSame('integer-value', $repo->get('2'));
        $this->assertSame('string-value', $repo->get('a'));
    }

    public function testManyDispatchesEventsForIntegerArrayKeys(): void
    {
        $repo = new Repository(new ArrayStore);
        $repo->put('1', 'cached', 60);

        $captured = [];
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->allows('hasListeners')->resolves(
            static fn (string $event): bool => in_array($event, [CacheHit::class, CacheMissed::class], true)
        );
        $dispatcher->allows('dispatch')->resolves(function (CacheHit|CacheMissed $event) use (&$captured): void {
            $captured[] = $event;
        });
        $repo->setEventDispatcher($dispatcher);

        $this->assertSame([1 => 'cached', 2 => null], $repo->many(['1', '2']));
        $this->assertCount(2, $captured);
        $this->assertInstanceOf(CacheHit::class, $captured[0]);
        $this->assertSame('1', $captured[0]->key);
        $this->assertSame('cached', $captured[0]->value);
        $this->assertInstanceOf(CacheMissed::class, $captured[1]);
        $this->assertSame('2', $captured[1]->key);
    }

    public function testItGetsAsString(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns('bar');

        $this->assertSame('bar', $repo->string('foo'));
    }

    public function testItThrowsExceptionWhenGettingNonStringAsString(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Cache value for key [foo] must be a string, integer given.'));

        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(123);

        $repo->string('foo');
    }

    public function testItGetsAsStringWithDefault(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->times(2)->with('foo')->returns(null);

        $this->assertSame('default', $repo->string('foo', 'default'));
        $this->assertSame('resolved', $repo->string('foo', fn (): string => 'resolved'));
    }

    public function testItGetsAsInteger(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(123);

        $this->assertSame(123, $repo->integer('foo'));
    }

    public function testItGetsAsIntegerFromExactFloat(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns((float) PHP_INT_MIN);

        $this->assertSame(PHP_INT_MIN, $repo->integer('foo'));
    }

    public function testItGetsAsIntegerFromNumericString(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns('123');

        $this->assertSame(123, $repo->integer('foo'));
    }

    public function testItGetsAsIntegerFromNumericStringable(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(new Stringable('123'));

        $this->assertSame(123, $repo->integer('foo'));
    }

    #[TestWith([['bar'], 'array'])]
    #[TestWith([434.99999999999994, 'double'])]
    #[TestWith([true, 'boolean'])]
    public function testIntegerTypedGetterThrowsExceptionForNonInteger(array|bool|float $value, string $type): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains("Cache value for key [foo] must be an integer, {$type} given.");

        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns($value);

        $repo->integer('foo');
    }

    public function testItThrowsExceptionWhenGettingNonIntegerAsInteger(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Cache value for key [foo] must be an integer, string given.'));

        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns('bar');
        $repo->integer('foo');
    }

    public function testItGetsAsIntegerWithDefault(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(null);

        $this->assertSame(456, $repo->integer('foo', 456));
    }

    public function testItThrowsExceptionWhenGettingFloatStringAsInteger(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Cache value for key [foo] must be an integer, string given.'));

        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns('1.5');
        $repo->integer('foo');
    }

    public function testItGetsAsFloat(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(1.5);

        $this->assertSame(1.5, $repo->float('foo'));
    }

    public function testItGetsAsFloatFromNumericString(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns('1.5');

        $this->assertSame(1.5, $repo->float('foo'));
    }

    public function testItGetsAsFloatFromNumericStringable(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(new Stringable('1.5'));

        $this->assertSame(1.5, $repo->float('foo'));
    }

    #[TestWith([['bar'], 'array'])]
    #[TestWith([true, 'boolean'])]
    public function testFloatTypedGetterThrowsExceptionForNonFloat(array|bool $value, string $type): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains("Cache value for key [foo] must be a float, {$type} given.");

        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns($value);

        $repo->float('foo');
    }

    public function testItThrowsExceptionWhenGettingNonFloatAsFloat(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Cache value for key [foo] must be a float, string given.'));

        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns('bar');
        $repo->float('foo');
    }

    public function testItGetsAsFloatWithDefault(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(null);

        $this->assertSame(2.5, $repo->float('foo', 2.5));
    }

    public function testItGetsAsBoolean(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(true);

        $this->assertTrue($repo->boolean('foo'));
    }

    public function testBooleanTypedGetterReturnsFalse(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(false);

        $this->assertFalse($repo->boolean('foo'));
    }

    public function testBooleanTypedGetterThrowsExceptionForNonBoolean(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Cache value for key [foo] must be a boolean, string given.');

        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns('true');

        $repo->boolean('foo');
    }

    public function testItThrowsExceptionWhenGettingNonBooleanAsBoolean(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Cache value for key [foo] must be a boolean, string given.'));

        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns('bar');
        $repo->boolean('foo');
    }

    public function testItGetsAsBooleanWithDefault(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(null);

        $this->assertFalse($repo->boolean('foo', false));
    }

    public function testItGetsAsArray(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(['bar', 'baz']);

        $this->assertSame(['bar', 'baz'], $repo->array('foo'));
    }

    public function testArrayTypedGetterReturnsAssociativeArray(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(['key' => 'value']);

        $this->assertSame(['key' => 'value'], $repo->array('foo'));
    }

    public function testItThrowsExceptionWhenGettingNonArrayAsArray(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Cache value for key [foo] must be an array, string given.'));

        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns('bar');

        $repo->array('foo');
    }

    public function testItGetsAsArrayWithDefault(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns(null);

        $this->assertSame(['default'], $repo->array('foo', ['default']));
    }

    #[DataProvider('typedGetterTypeMismatchProvider')]
    public function testTypedGettersReportTypeMismatchesForEnumKeys(string $method, int|string $value, string $message): void
    {
        $this->expectExceptionObject(new InvalidArgumentException($message));

        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('foo')->returns($value);
        $repo->{$method}(TestCacheKey::Foo);
    }

    /**
     * Provide typed getter values and their expected mismatch messages.
     *
     * @return array<array{string, int|string, string}>
     */
    public static function typedGetterTypeMismatchProvider(): array
    {
        return [
            ['string', 123, 'Cache value for key [foo] must be a string, integer given.'],
            ['integer', 'bar', 'Cache value for key [foo] must be an integer, string given.'],
            ['float', 'bar', 'Cache value for key [foo] must be a float, string given.'],
            ['boolean', 'bar', 'Cache value for key [foo] must be a boolean, string given.'],
            ['array', 'bar', 'Cache value for key [foo] must be an array, string given.'],
        ];
    }

    public function testRememberFiresEventsWithRedisStore(): void
    {
        $store = Double::for(RedisStore::class)->strict();
        $store->expects('withPinnedConnection')->never();
        $store->expects('get')->with('foo')->returns(null);
        $store->expects('put')->with('foo', 'bar', 10)->returns(true);

        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->returns(true);
        $events->expects('dispatch')->times(4); // RetrievingKey, CacheMissed, WritingKey, KeyWritten

        $repository = new Repository($store);
        $repository->setEventDispatcher($events);

        $result = $repository->remember('foo', 10, fn () => 'bar');

        $this->assertSame('bar', $result);
    }

    public function testRememberForeverFiresEventsWithRedisStore(): void
    {
        $store = Double::for(RedisStore::class)->strict();
        $store->expects('withPinnedConnection')->never();
        $store->expects('get')->with('foo')->returns(null);
        $store->expects('forever')->with('foo', 'bar')->returns(true);

        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->returns(true);
        $events->expects('dispatch')->times(4); // RetrievingKey, CacheMissed, WritingKey, KeyWritten

        $repository = new Repository($store);
        $repository->setEventDispatcher($events);

        $result = $repository->rememberForever('foo', fn () => 'bar');

        $this->assertSame('bar', $result);
    }

    public function testRememberHitFiresEventsWithRedisStore(): void
    {
        $store = Double::for(RedisStore::class)->strict();
        $store->expects('withPinnedConnection')->never();
        $store->expects('get')->with('foo')->returns('cached');

        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->returns(true);
        $events->expects('dispatch')->times(2); // RetrievingKey, CacheHit

        $repository = new Repository($store);
        $repository->setEventDispatcher($events);

        $result = $repository->remember('foo', 10, fn () => 'bar');

        $this->assertSame('cached', $result);
    }

    public function testRememberSkipsDispatchWhenCacheEventsHaveNoListeners(): void
    {
        $store = Double::for(RedisStore::class)->strict();
        $store->expects('withPinnedConnection')->never();
        $store->expects('get')->with('foo')->returns(null);
        $store->expects('put')->with('foo', 'bar', 10);

        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->times(4)->returns(false);
        $events->expects('dispatch')->never();

        $repository = new Repository($store);
        $repository->setEventDispatcher($events);

        $result = $repository->remember('foo', 10, fn () => 'bar');

        $this->assertSame('bar', $result);
    }

    public function testRememberNullableFiresEventsWithNullPayloadOnCacheMiss(): void
    {
        $store = Double::for(RedisStore::class)->strict();
        $store->expects('withPinnedConnection')->never();
        $store->expects('get')->with('foo')->returns(null);
        $store->expects('put')->with('foo', StoredValue::NULL_SENTINEL, 10)->returns(true);

        $captured = [];
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->returns(true);
        $events->allows('dispatch')
            ->resolves(function ($event) use (&$captured) {
                $captured[] = $event;
            });

        $repository = new Repository($store);
        $repository->setEventDispatcher($events);

        $result = $repository->rememberNullable('foo', 10, fn () => null);

        $this->assertNull($result);

        // Miss path fires four events: RetrievingKey, CacheMissed, WritingKey, KeyWritten.
        $this->assertCount(4, $captured);

        $writingKey = array_values(array_filter($captured, fn ($e) => $e instanceof WritingKey))[0] ?? null;
        $keyWritten = array_values(array_filter($captured, fn ($e) => $e instanceof KeyWritten))[0] ?? null;

        $this->assertNotNull($writingKey);
        $this->assertNotNull($keyWritten);
        // Null, not the sentinel value.
        $this->assertNull($writingKey->value);
        $this->assertNull($keyWritten->value);
    }

    public function testRememberForeverNullableFiresEventsWithNullPayloadOnCacheMiss(): void
    {
        $store = Double::for(RedisStore::class)->strict();
        $store->expects('withPinnedConnection')->never();
        $store->expects('get')->with('foo')->returns(null);
        $store->expects('forever')->with('foo', StoredValue::NULL_SENTINEL)->returns(true);

        $captured = [];
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->returns(true);
        $events->allows('dispatch')
            ->resolves(function ($event) use (&$captured) {
                $captured[] = $event;
            });

        $repository = new Repository($store);
        $repository->setEventDispatcher($events);

        $result = $repository->rememberForeverNullable('foo', fn () => null);

        $this->assertNull($result);

        // Miss path fires four events: RetrievingKey, CacheMissed, WritingKey, KeyWritten.
        $this->assertCount(4, $captured);

        $writingKey = array_values(array_filter($captured, fn ($e) => $e instanceof WritingKey))[0] ?? null;
        $keyWritten = array_values(array_filter($captured, fn ($e) => $e instanceof KeyWritten))[0] ?? null;

        $this->assertNotNull($writingKey);
        $this->assertNotNull($keyWritten);
        // Null, not the sentinel value.
        $this->assertNull($writingKey->value);
        $this->assertNull($keyWritten->value);
    }

    public function testNullableRefreshEventsExposeOnlyTheValue(): void
    {
        $repo = new Repository(new ArrayStore);
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->returns(true);
        $captured = [];
        $events->allows('dispatch')->resolves(function ($event) use (&$captured): void {
            if ($event instanceof WritingKey || $event instanceof KeyWritten || $event instanceof CacheHit) {
                $captured[] = [$event::class, $event->key, $event->value];
            }
        });
        $repo->setEventDispatcher($events);

        $repo->staleWhileRevalidateNullable('foo', 10, 20, 5, fn () => null);
        $repo->get('foo');

        $this->assertSame([
            [WritingKey::class, 'foo', null],
            [KeyWritten::class, 'foo', null],
            [CacheHit::class, 'foo', null],
        ], $captured);
    }

    public function testRememberNullableFiresHitEventWithNullPayloadOnSentinelRetrieval(): void
    {
        $store = Double::for(RedisStore::class)->strict();
        $store->expects('withPinnedConnection')->never();
        $store->expects('get')->with('foo')->returns(StoredValue::NULL_SENTINEL);

        $captured = [];
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->returns(true);
        $events->allows('dispatch')
            ->resolves(function ($event) use (&$captured) {
                $captured[] = $event;
            });

        $repository = new Repository($store);
        $repository->setEventDispatcher($events);

        $result = $repository->rememberNullable('foo', 10, fn () => 'should-not-run');

        $this->assertNull($result);

        // Hit path fires two events: RetrievingKey, CacheHit.
        $this->assertCount(2, $captured);

        $cacheHit = array_values(array_filter($captured, fn ($e) => $e instanceof CacheHit))[0] ?? null;
        $this->assertNotNull($cacheHit);
        // Null, not the sentinel value.
        $this->assertNull($cacheHit->value);
    }

    public function testManyFiresCacheHitWithNullPayloadForCachedNullEntry(): void
    {
        // Real ArrayStore so the sentinel genuinely round-trips through serialize.
        $repo = new Repository(new ArrayStore(serializesValues: true));
        $repo->rememberNullable('k', 60, fn () => null);

        // Capture only the many() read-path events by attaching the dispatcher
        // after the write.
        $captured = [];
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->returns(true);
        $events->allows('dispatch')
            ->resolves(function ($event) use (&$captured) {
                $captured[] = $event;
            });
        $repo->setEventDispatcher($events);

        $result = $repo->many(['k']);

        $this->assertSame(['k' => null], $result);
        $this->assertCount(2, $captured);
        $this->assertInstanceOf(RetrievingManyKeys::class, $captured[0]);
        $this->assertInstanceOf(CacheHit::class, $captured[1]);
        // Null, not the sentinel value.
        $this->assertNull($captured[1]->value);
        $this->assertEmpty(array_filter($captured, fn ($e) => $e instanceof CacheMissed));
    }

    public function testRememberWorksWithoutPinnableStore(): void
    {
        $store = Double::for(ArrayStore::class)->strict();
        $store->expects('get')->with('foo')->returns(null);
        $store->expects('put')->with('foo', 'bar', 10);

        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->returns(true);
        $events->allows('dispatch')->with(Argument::any())->returns(null);

        $repository = new Repository($store);
        $repository->setEventDispatcher($events);

        $result = $repository->remember('foo', 10, fn () => 'bar');

        $this->assertSame('bar', $result);
    }

    public function testTaggedRepositoryForwardsLockNamesUnchanged(): void
    {
        $repository = new Repository(new ArrayStore);
        $tagged = $repository->tags(['users']);

        $lock = $tagged->lock('job-lock', 10);

        $this->assertTrue($lock->get());
        $this->assertTrue($repository->lock('job-lock', 10)->isLocked());
        $this->assertTrue($tagged->restoreLock('job-lock', $lock->owner())->release());
        $this->assertFalse($repository->lock('job-lock', 10)->isLocked());
    }

    public function testLockMethodsThrowBadMethodCallExceptionWhenStoreDoesNotImplementLockProvider(): void
    {
        $repository = new Repository(Double::for(Store::class)->strict());

        $this->assertFalse($repository->supportsLocks());

        foreach ([
            fn () => $repository->lock('foo', 10),
            fn () => $repository->restoreLock('foo', 'owner'),
            fn () => $repository->withoutOverlapping('foo', fn (): string => 'bar', lockFor: 5),
            fn () => $repository->funnel('foo'),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected BadMethodCallException.');
            } catch (BadMethodCallException $exception) {
                $this->assertSame('This cache store does not support locks.', $exception->getMessage());
            }
        }
    }

    public function testLockMethodsPreserveCompositeStoreExceptions(): void
    {
        $stackRepository = new Repository(new StackStore([Double::for(Store::class)->strict()]));

        $this->assertFalse($stackRepository->supportsLocks());

        foreach ([
            fn () => $stackRepository->lock('foo', 10),
            fn () => $stackRepository->restoreLock('foo', 'owner'),
            fn () => $stackRepository->withoutOverlapping('foo', fn (): string => 'bar', lockFor: 5),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected NotSupportedException.');
            } catch (NotSupportedException $exception) {
                $this->assertStringContainsString('does not support locks', $exception->getMessage());
            }
        }

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIs('This cache store does not support locks.');

        $stackRepository->funnel('foo');
    }

    /**
     * Create a repository with mocked storage and event dispatching.
     */
    protected function getRepository(): Repository
    {
        // A plain dispatcher reports no listeners, so the repository would skip building events.
        $dispatcher = new EventFake(new EventDispatcher(new Container));
        $repository = new Repository(Double::for(Store::class)->strict());

        $repository->setEventDispatcher($dispatcher);

        return $repository;
    }

    /**
     * Get the fixed date used by cache expiration tests.
     */
    protected static function getTestDate(): string
    {
        return '2030-07-25 12:13:14 UTC';
    }
}

enum TestCacheKey: string
{
    case Foo = 'foo';
    case Bar = 'bar';
}
