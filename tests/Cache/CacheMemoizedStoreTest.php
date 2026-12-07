<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use BadMethodCallException;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Events\CacheHit;
use Hypervel\Cache\Events\CacheMissed;
use Hypervel\Cache\Events\RetrievingManyKeys;
use Hypervel\Cache\MemoizedStore;
use Hypervel\Cache\NullSentinel;
use Hypervel\Cache\NullStore;
use Hypervel\Cache\Repository;
use Hypervel\Cache\SessionStore;
use Hypervel\Cache\StackStore;
use Hypervel\Cache\StackStoreProxy;
use Hypervel\Cache\TagMode;
use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Session\ArraySessionHandler;
use Hypervel\Session\Store as Session;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;

use function array_filter;
use function serialize;
use function sprintf;
use function unserialize;

class CacheMemoizedStoreTest extends TestCase
{
    use VerifiesDoubles;

    public function testExposesTheUnderlyingStore(): void
    {
        $innerStore = new ArrayStore;
        $store = new MemoizedStore('test', new Repository($innerStore));

        $this->assertSame($innerStore, $store->getInnerStore());
    }

    public function testTouchExtendsTtl(): void
    {
        $store = new MemoizedStore('test', new Repository(new ArrayStore));

        CarbonImmutable::setTestNow($now = CarbonImmutable::now());

        $store->put('foo', 'bar', 30);
        $store->touch('foo', 60);

        CarbonImmutable::setTestNow($now->addSeconds(45));

        $this->assertSame('bar', $store->get('foo'));
    }

    public function testNullSentinelRoundTripsThroughMemoizedStore(): void
    {
        $innerRepo = new Repository(new ArrayStore(serializesValues: true));
        $memoized = new MemoizedStore('memoized', $innerRepo);
        $outerRepo = new Repository($memoized);

        $result1 = $outerRepo->rememberNullable('k', 60, fn () => null);
        $this->assertNull($result1);

        $this->assertSame(NullSentinel::VALUE, $memoized->getRaw('k'));

        $invoked = false;
        $result2 = $outerRepo->rememberNullable('k', 60, function () use (&$invoked) {
            $invoked = true;
            return 'should-not-run';
        });
        $this->assertNull($result2);
        $this->assertFalse($invoked, 'Callback must not re-run — proves the RawReadable seam works across the memo layer');
    }

    public function testAuthoritativeReadBypassesMemoizedValueWithoutUpdatingMemo(): void
    {
        $repository = new Repository(new ArrayStore);
        $store = new MemoizedStore('memoized', $repository);

        $repository->put('key', 'stale', 60);
        $this->assertSame('stale', $store->getRaw('key'));

        $repository->put('key', 'fresh', 60);

        $this->assertSame('fresh', $store->getAuthoritativeRaw('key'));
        $this->assertSame('stale', $store->getRaw('key'));
    }

    public function testPlainRememberTreatsCachedSentinelAsHitThroughMemoizedStore(): void
    {
        $innerRepo = new Repository(new ArrayStore(serializesValues: true));
        $outerRepo = new Repository(new MemoizedStore('memoized', $innerRepo));

        $outerRepo->rememberNullable('k', 60, fn () => null);

        $invoked = false;
        $result = $outerRepo->remember('k', 60, function () use (&$invoked) {
            $invoked = true;
            return 'should-not-run';
        });

        $this->assertNull($result);
        $this->assertFalse($invoked);
    }

    public function testPlainFlexibleTreatsCachedSentinelAsHitThroughMemoizedStore(): void
    {
        $innerRepo = new Repository(new ArrayStore(serializesValues: true));
        $outerRepo = new Repository(new MemoizedStore('memoized', $innerRepo));

        $outerRepo->flexibleNullable('k', [60, 120], fn () => null);

        $invoked = false;
        $result = $outerRepo->flexible('k', [60, 120], function () use (&$invoked) {
            $invoked = true;
            return 'should-not-run';
        });

        $this->assertNull($result);
        $this->assertFalse($invoked);
    }

    public function testIncompleteClassHandlerRunsOnceAcrossMemoizedRepositories(): void
    {
        $innerRepo = new Repository(new ArrayStore);
        $innerRepo->forever(
            'key',
            unserialize(serialize(new stdClass), ['allowed_classes' => false])
        );

        $handled = [];

        Repository::handleUnserializableClassUsing(function (string $key, ?string $class) use (&$handled): void {
            $handled[] = [$key, $class];
        });

        $outerRepo = new Repository(new MemoizedStore('memoized', $innerRepo));

        $outerRepo->get('key');
        $outerRepo->get('key');

        $this->assertSame([['key', 'stdClass']], $handled);
    }

    public function testPutManyWithEmptyInputReturnsDelegatedRepositoryResult(): void
    {
        $repository = Double::for(Repository::class)->strict();
        $repository->expects('putMany')->with([], 60)->returns(false);

        $store = new MemoizedStore('memoized', $repository);

        $this->assertFalse($store->putMany([], 60));
    }

    public function testPutManyInvalidatesMemoizedValues(): void
    {
        $repository = new Repository(new ArrayStore);
        $store = new MemoizedStore('memoized', $repository);

        $store->put('foo', 'old', 60);

        $this->assertSame('old', $store->get('foo'));
        $this->assertTrue($store->putMany(['foo' => 'new'], 60));
        $this->assertSame('new', $store->get('foo'));
    }

    #[DataProvider('addTtls')]
    public function testAddDoesNotOverwriteAValueHiddenByAMemoizedMiss(?int $ttl): void
    {
        $repository = new Repository(new ArrayStore);
        $memoized = new Repository(new MemoizedStore('memoized', $repository));

        $this->assertNull($memoized->get('key'));
        $repository->put('key', 'other-writer', 60);

        $this->assertFalse($memoized->add('key', 'replacement', $ttl));
        $this->assertSame('other-writer', $repository->get('key'));
        $this->assertSame('other-writer', $memoized->get('key'));
    }

    #[DataProvider('addTtls')]
    public function testAddStoresAValueHiddenByAStaleMemoizedHit(?int $ttl): void
    {
        $repository = new Repository(new ArrayStore);
        $memoized = new Repository(new MemoizedStore('memoized', $repository));

        $repository->put('key', 'stale', 60);
        $this->assertSame('stale', $memoized->get('key'));
        $repository->forget('key');

        $this->assertTrue($memoized->add('key', 'replacement', $ttl));
        $this->assertSame('replacement', $repository->get('key'));
        $this->assertSame('replacement', $memoized->get('key'));
    }

    /**
     * Provide omitted and finite add TTLs.
     */
    public static function addTtls(): array
    {
        return [
            'without ttl' => [null],
            'with ttl' => [60],
        ];
    }

    public function testTagSupportDelegatesToTheUnderlyingStore(): void
    {
        $taggable = new MemoizedStore('array', new Repository(new ArrayStore));
        $nonTaggable = new MemoizedStore('test', new Repository(Double::for(Store::class)->strict()));

        $this->assertTrue($taggable->supportsTags());
        $this->assertSame(TagMode::All, $taggable->getTagMode());
        $this->assertFalse($nonTaggable->supportsTags());

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIs('This cache store does not support tagging.');

        $nonTaggable->getTagMode();
    }

    public function testWarmTaggedMemoDoesNotReadTagVersions(): void
    {
        $store = new class extends ArrayStore {
            public array $reads = [];

            /**
             * Record the key, then retrieve the item from the cache.
             */
            public function get(string $key): mixed
            {
                $this->reads[] = $key;

                return parent::get($key);
            }
        };
        $repository = new Repository($store);
        $memoized = new Repository(new MemoizedStore('array', $repository));

        $repository->tags(['foo', 'bar'])->put('name', 'Tim', 60);
        $this->assertSame('Tim', $memoized->tags(['foo', 'bar'])->get('name'));

        $store->reads = [];

        $this->assertSame('Tim', $memoized->tags(['foo', 'bar'])->get('name'));
        $this->assertSame([], $store->reads);
    }

    public function testEquivalentTagListsShareMemoizedValues(): void
    {
        $repository = new Repository(new ArrayStore);
        $memoized = new Repository(new MemoizedStore('array', $repository));
        $filtered = array_filter(['users', null, 'active']);

        $repository->tags(['users', '1'])->put('name', 'Tim', 60);
        $repository->tags(['users', 'active'])->put('name', 'Tim', 60);
        $this->assertSame('Tim', $memoized->tags(['users', 1])->get('name'));
        $this->assertSame('Tim', $memoized->tags($filtered)->get('name'));

        $memoized->tags(['users', '1'])->put('name', 'Taylor', 60);
        $memoized->tags(['users', 'active'])->put('name', 'Taylor', 60);

        $this->assertSame('Taylor', $memoized->tags(['users', 1])->get('name'));
        $this->assertSame('Taylor', $memoized->tags($filtered)->get('name'));
    }

    public function testFailedFlushStillForgetsTaggedMemoizedValues(): void
    {
        $failure = new RuntimeException('Flush failed.');
        $repository = new Repository(new class($failure) extends ArrayStore {
            /**
             * Create a new store that fails after flushing.
             */
            public function __construct(private RuntimeException $failure)
            {
                parent::__construct();
            }

            /**
             * Remove all items from the cache, then fail.
             */
            public function flush(): bool
            {
                parent::flush();

                throw $this->failure;
            }
        });
        $memoized = new Repository(new MemoizedStore('array', $repository));

        $repository->tags(['users'])->put('name', 'Tim', 60);
        $this->assertSame('Tim', $memoized->tags(['users'])->get('name'));

        $thrown = null;

        try {
            $memoized->flush();
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        $this->assertSame($failure, $thrown);
        $this->assertNull($memoized->tags(['users'])->get('name'));
    }

    public function testClonedTaggedCacheChangesIndependentlyOfTheOriginal(): void
    {
        $repository = new Repository(new ArrayStore);
        $memoized = new Repository(new MemoizedStore('array', $repository));

        $repository->tags(['users'])->put('name', 'Tim', 60);
        $tagged = $memoized->tags(['users']);
        $this->assertSame('Tim', $tagged->get('name'));

        $copy = clone $tagged;
        $copy->put('clone-only', 'value', 60);

        $this->assertSame('value', $copy->get('clone-only'));
        $this->assertNull($repository->tags(['users'])->get('clone-only'));

        $copy->flush();

        $this->assertNull($copy->get('name'));
        $this->assertNull($copy->tags(['users'])->get('name'));
        $this->assertSame('Tim', $tagged->get('name'));
        $this->assertSame('Tim', $repository->tags(['users'])->get('name'));
    }

    public function testMemoizedStoreCanWrapStackStore(): void
    {
        $stackRepo = $this->createStackRepository();
        $memoizedRepo = new Repository(new MemoizedStore('stack', $stackRepo));

        $invocations = 0;
        $first = $memoizedRepo->remember('permission.roles', 60, function () use (&$invocations) {
            ++$invocations;

            return ['writer' => ['edit articles']];
        });

        $second = $memoizedRepo->remember('permission.roles', 60, function () use (&$invocations) {
            ++$invocations;

            return ['writer' => ['stale value']];
        });

        $this->assertSame(['writer' => ['edit articles']], $first);
        $this->assertSame(['writer' => ['edit articles']], $second);
        $this->assertSame(1, $invocations);

        $freshMemoizedRepo = new Repository(new MemoizedStore('stack', $stackRepo));

        $this->assertSame(['writer' => ['edit articles']], $freshMemoizedRepo->get('permission.roles'));
    }

    public function testMemoizedStorePreservesCachedNullHitsWhenWrappingStackStore(): void
    {
        $stackRepo = $this->createStackRepository();
        $memoizedRepo = new Repository(new MemoizedStore('stack', $stackRepo));

        $invocations = 0;
        $first = $memoizedRepo->rememberNullable('permission.missing', 60, function () use (&$invocations) {
            ++$invocations;

            return null;
        });

        $second = $memoizedRepo->remember('permission.missing', 60, function () use (&$invocations) {
            ++$invocations;

            return 'should-not-run';
        });

        $this->assertNull($first);
        $this->assertNull($second);
        $this->assertSame(['permission.missing' => null], $memoizedRepo->many(['permission.missing']));
        $this->assertSame(1, $invocations);
    }

    public function testManyFiresCacheHitNotCacheMissedForSentinelThroughMemoizedStore(): void
    {
        $innerRepo = new Repository(new ArrayStore(serializesValues: true));
        $outerRepo = new Repository(new MemoizedStore('memoized', $innerRepo));

        $outerRepo->rememberNullable('k', 60, fn () => null);

        // Capture only the many() read-path events by attaching the dispatcher
        // after the write.
        $captured = [];
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->returns(true);
        $events->allows('dispatch')
            ->resolves(function ($event) use (&$captured) {
                $captured[] = $event;
            });
        $outerRepo->setEventDispatcher($events);

        $result = $outerRepo->many(['k']);

        $this->assertSame(['k' => null], $result);
        $this->assertCount(2, $captured);
        $this->assertInstanceOf(RetrievingManyKeys::class, $captured[0]);
        $this->assertInstanceOf(CacheHit::class, $captured[1]);
        // Null, not the sentinel value.
        $this->assertNull($captured[1]->value);
        $this->assertEmpty(array_filter($captured, fn ($e) => $e instanceof CacheMissed));
    }

    public function testLockFlushCapabilityDelegatesToUnderlyingStore(): void
    {
        $flushable = new MemoizedStore('test', new Repository(new ArrayStore));
        $nonFlushableStore = Double::for(Store::class)->strict();
        $nonFlushable = new MemoizedStore('test', new Repository($nonFlushableStore));

        $this->assertTrue($flushable->supportsFlushingLocks());
        $this->assertFalse($nonFlushable->supportsFlushingLocks());
    }

    public function testLocksCanBeFlushedWhenUnderlyingStoreSupportsIt(): void
    {
        $store = new MemoizedStore('test', new Repository(new ArrayStore));
        $this->assertTrue($store->flushLocks());
    }

    public function testFlushLocksDelegatesToUnderlyingStore(): void
    {
        $store = Double::for(Store::class, CanFlushLocks::class)->strict();
        $store->expects('supportsFlushingLocks')->returns(true);
        $store->expects('flushLocks')->returns(true);

        $memoized = new MemoizedStore('test', new Repository($store));

        $this->assertTrue($memoized->flushLocks());
    }

    public function testFlushLocksThrowsWhenUnderlyingStoreDoesNotSupportIt(): void
    {
        $store = new SessionStore(new Session('test', new ArraySessionHandler(10)));

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIs(sprintf(
            'The memoized cache store\'s underlying store [%s] does not support flushing locks.',
            $store::class
        ));

        (new MemoizedStore('test', new Repository($store)))->flushLocks();
    }

    public function testFlushLocksRejectsUnsupportedUnderlyingStore(): void
    {
        $store = Double::for(Store::class, CanFlushLocks::class)->strict();
        $store->expects('supportsFlushingLocks')->returns(false);
        $store->expects('flushLocks')->never();

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIs(sprintf(
            'The memoized cache store\'s underlying store [%s] does not support flushing locks.',
            $store::class
        ));

        (new MemoizedStore('test', new Repository($store)))->flushLocks();
    }

    public function testSeparateLockStoreReportingDelegatesToUnderlyingStore(): void
    {
        $separate = new MemoizedStore('test', new Repository(new ArrayStore));
        $shared = new MemoizedStore('test', new Repository(new NullStore));

        $this->assertTrue($separate->hasSeparateLockStore());
        $this->assertFalse($shared->hasSeparateLockStore());
    }

    public function testSupportsLocksReflectsUnderlyingStoreCapability(): void
    {
        $supported = new MemoizedStore('test', new Repository(new StackStore([new ArrayStore])));
        $unsupported = new MemoizedStore('test', new Repository(new StackStore([Double::for(Store::class)->strict()])));

        $this->assertTrue($supported->supportsLocks());
        $this->assertFalse($unsupported->supportsLocks());

        $disabled = Double::for(Store::class, LockProvider::class)->strict();
        $disabled->expects('supportsLocks')->returns(false);
        $disabled->expects('lock')->never();

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIs('This cache store does not support locks.');

        (new MemoizedStore('test', new Repository($disabled)))->lock('key');
    }

    /**
     * Create a repository with two array cache layers.
     */
    protected function createStackRepository(): Repository
    {
        return new Repository(new StackStore([
            new StackStoreProxy(new ArrayStore(serializesValues: true), 3),
            new StackStoreProxy(new ArrayStore(serializesValues: true)),
        ]));
    }
}
