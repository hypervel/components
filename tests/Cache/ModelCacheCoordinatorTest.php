<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use Carbon\CarbonInterval;
use Closure;
use Hypervel\Cache\ArrayLock;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Events\ForgettingKey;
use Hypervel\Cache\Events\KeyWritten;
use Hypervel\Cache\Events\WritingKey;
use Hypervel\Cache\Exceptions\UnsupportedModelCacheStoreException;
use Hypervel\Cache\FailoverStore;
use Hypervel\Cache\Lock;
use Hypervel\Cache\MemoizedStore;
use Hypervel\Cache\ModelCacheCoordinator;
use Hypervel\Cache\ModelCacheFill;
use Hypervel\Cache\NullStore;
use Hypervel\Cache\Repository;
use Hypervel\Cache\StackStore;
use Hypervel\Cache\StackStoreProxy;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Cache\Lock as LockContract;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\LockTimeoutException;
use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Engine\Channel;
use Hypervel\Events\Dispatcher;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Sleep;
use Hypervel\Tests\Cache\Fixtures\FailingWriteCoordinatorArrayStore;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_any;
use function count;
use function Hypervel\Coroutine\parallel;
use function is_array;
use function strlen;

class ModelCacheCoordinatorTest extends TestCase
{
    use VerifiesDoubles;

    protected Closure $source;

    protected Container $container;

    protected function setUp(): void
    {
        parent::setUp();

        $this->container = new Container;
        $this->container->instance('db.transactions', new DatabaseTransactionsManager);
        $this->source = static fn (): never => throw new RuntimeException('A source model must not be constructed without a transaction.');
    }

    public function testCachedPositiveAndNullValuesReturnWithoutLockingOrReading(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $repository = new Repository(new ArrayStore);
        $reads = 0;

        $this->assertSame('user', $coordinator->fill(
            $repository,
            $this->source,
            'positive',
            300,
            function () use (&$reads): string {
                ++$reads;

                return 'user';
            },
        ));
        $this->assertNull($coordinator->fill(
            $repository,
            $this->source,
            'null',
            300,
            function () use (&$reads): null {
                ++$reads;

                return null;
            },
        ));

        $this->assertSame('user', $coordinator->fill(
            $repository,
            $this->source,
            'positive',
            300,
            fn () => throw new RuntimeException('The source must not be read on a cache hit.'),
        ));
        $this->assertNull($coordinator->fill(
            $repository,
            $this->source,
            'null',
            300,
            fn () => throw new RuntimeException('The source must not be read on a cached-null hit.'),
        ));
        $this->assertSame(2, $reads);
    }

    public function testColdFillDoubleChecksAfterLockAcquisition(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $seedRepository = new Repository(new ArrayStore);
        $coordinator->fill($seedRepository, $this->source, 'seed', 300, fn (): string => 'published');
        $envelope = $seedRepository->getStore()->get('seed');

        $repository = Double::for(CacheRepository::class)->strict();
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $lock = Double::for(RefreshableLock::class)->strict();

        $repository->expects('get')->times(2)->with('key')->returns(null, $envelope);
        $repository->expects('getStore')->returns($store);
        $repository->expects('put')->never();
        $store->expects('lock')->with(Argument::type('string'), 10)->returns($lock);
        $lock->expects('get')->with(Argument::type(Closure::class))->resolves(
            static fn (Closure $callback): mixed => $callback(),
        );

        $this->assertSame('published', $coordinator->fill(
            $repository,
            $this->source,
            'key',
            300,
            fn () => throw new RuntimeException('The source must not be read after a warm double-check.'),
        ));
    }

    public function testColdFillDoubleChecksPastAMemoizedMissAndRemembersTheFill(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $backingRepository = new Repository(new ArrayStore);
        $memoizedRepository = new Repository(new MemoizedStore('array', $backingRepository));

        $this->assertNull($memoizedRepository->get('key'));

        // Another request fills the entry after this coroutine remembered the miss.
        $coordinator->fill($backingRepository, $this->source, 'key', 300, fn (): string => 'published');

        $this->assertSame('published', $coordinator->fill(
            $memoizedRepository,
            $this->source,
            'key',
            300,
            fn (): never => throw new RuntimeException('The source must not be read after a warm double-check.'),
        ));

        $backingRepository->forget('key');

        $this->assertSame('published', $coordinator->fill(
            $memoizedRepository,
            $this->source,
            'key',
            300,
            fn (): never => throw new RuntimeException('The double-checked value must be reused without locking.'),
        ));
    }

    public function testPublishedFillIsRememberedForTheCurrentCoroutine(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $backingRepository = new Repository(new ArrayStore);
        $memoizedRepository = new Repository(new MemoizedStore('array', $backingRepository));

        $this->assertSame('user', $coordinator->fill($memoizedRepository, $this->source, 'key', 300, fn (): string => 'user'));

        $backingRepository->forget('key');

        $this->assertSame('user', $coordinator->fill(
            $memoizedRepository,
            $this->source,
            'key',
            300,
            fn (): never => throw new RuntimeException('The published value must be reused without locking.'),
        ));
    }

    public function testPrefetchKeysAreReadWithTheKeyWhenThatSavesARoundTrip(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $seedRepository = new Repository(new ArrayStore);
        $coordinator->fill($seedRepository, $this->source, 'key', 300, fn (): string => 'cached');
        $envelope = $seedRepository->getStore()->get('key');
        $hit = fn (): never => throw new RuntimeException('The source must not be read on a cache hit.');

        $batchingStore = new MemoizedStore('null', new Repository(new NullStore));
        $repository = Double::for(CacheRepository::class)->strict();
        $repository->allows('getStore')->returns($batchingStore);
        $repository->expects('many')->with(['key', 'next'])->returns(['key' => $envelope, 'next' => 'token']);

        $this->assertSame('cached', $coordinator->fill($repository, $this->source, 'key', 300, $hit, prefetchKeys: fn (): array => ['next']));

        // A key the memoized store already holds is read on its own.
        $batchingStore->memoize('key', fn (): array => $envelope);
        $repository = Double::for(CacheRepository::class)->strict();
        $repository->allows('getStore')->returns($batchingStore);
        $repository->expects('get')->with('key')->returns($envelope);
        $unused = fn (): never => throw new RuntimeException('The other keys must not be built when they are not read.');

        $this->assertSame('cached', $coordinator->fill($repository, $this->source, 'key', 300, $hit, prefetchKeys: $unused));

        // So is one in a store that reads each key of a batch on its own.
        $memoizedRepository = new Repository(new MemoizedStore('array', $seedRepository));

        $this->assertSame('cached', $coordinator->fill($memoizedRepository, $this->source, 'key', 300, $hit, prefetchKeys: $unused));
    }

    #[TestWith([WritingKey::class])]
    #[TestWith([KeyWritten::class])]
    public function testInvalidationDuringPublicationClearsTheStoreAndMemo(string $event): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $cache = new Repository(new ArrayStore);
        $memo = new Repository(new MemoizedStore('array', $cache));
        $events = new Dispatcher($this->container);
        $cache->setEventDispatcher($events);
        $events->listen($event, static fn () => $coordinator->invalidate($cache, 'key'));

        $this->assertSame('original', $coordinator->fill($memo, $this->source, 'key', 300, fn () => 'original'));
        $this->assertNull($cache->get('key'));
        $this->assertNull($memo->get('key'));
    }

    public function testInvalidationSurvivesAnExceptionAfterTheWrite(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $cache = new Repository(new ArrayStore);
        $events = new Dispatcher($this->container);
        $cache->setEventDispatcher($events);
        $failure = new RuntimeException('Listener failed');
        $events->listen(WritingKey::class, static fn () => $coordinator->invalidate($cache, 'key'));
        $events->listen(KeyWritten::class, static fn () => throw $failure);

        try {
            $coordinator->fill($cache, $this->source, 'key', 300, fn () => 'original');
            $this->fail('Expected the listener exception.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertNull($cache->get('key'));
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function testDualFailureDuringInvalidatedCleanupPrefersCancellationAndReportsDisplacedFailure(
        bool $primaryCanceled,
        bool $cleanupCanceled,
    ): void {
        Container::setInstance($this->container);
        $primary = $primaryCanceled ? new CanceledException('primary canceled') : new RuntimeException('primary failure');
        $cleanup = $cleanupCanceled ? new CanceledException('cleanup canceled') : new RuntimeException('cleanup failure');
        $expectedThrown = $cleanupCanceled && ! $primaryCanceled ? $cleanup : $primary;
        $expectedReported = $expectedThrown === $primary ? $cleanup : $primary;

        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($expectedReported));
        $this->container->instance(ExceptionHandler::class, $handler);

        $coordinator = new ModelCacheCoordinator($this->container);
        $cache = new Repository(new ArrayStore);
        $events = new Dispatcher($this->container);
        $cache->setEventDispatcher($events);
        $forgettingAttempts = 0;

        $events->listen(KeyWritten::class, static fn () => $coordinator->invalidate($cache, 'key'));
        $events->listen(ForgettingKey::class, static function () use (&$forgettingAttempts, $primary, $cleanup): void {
            throw ++$forgettingAttempts === 1 ? $primary : $cleanup;
        });

        $thrown = null;

        try {
            $coordinator->fill($cache, $this->source, 'key', 300, fn () => 'original');
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        $this->assertSame($expectedThrown, $thrown);
    }

    public function testLazyWriterCanInvalidateTheFillBeforePublication(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $cache = new Repository(new ArrayStore);
        $coordinator->fill($cache, $this->source, 'key', 300, fn () => 'original', writeCache: function () use ($coordinator, $cache): Repository {
            $coordinator->invalidate($cache, 'key');

            return $cache;
        });

        $this->assertNull($cache->get('key'));
    }

    public function testExpiredFillCannotOverwriteANestedFill(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $cache = new Repository(new ArrayStore);
        $coordinator->fill($cache, $this->source, 'key', 300, function () use ($coordinator, $cache): string {
            CarbonImmutable::withTestNow(CarbonImmutable::now()->addMinute(), function () use ($coordinator, $cache): void {
                $coordinator->fill($cache, $this->source, 'key', 300, fn () => 'new');
            });

            return 'original';
        });

        $this->assertSame('new', $coordinator->fill($cache, $this->source, 'key', 300, fn () => 'miss'));
    }

    public function testFailedPublicationIsNotRemembered(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $memoizedRepository = new Repository(new MemoizedStore(
            'array',
            new Repository(new FailingWriteCoordinatorArrayStore),
        ));
        $reads = 0;

        for ($iteration = 0; $iteration < 2; ++$iteration) {
            $this->assertSame('user', $coordinator->fill(
                $memoizedRepository,
                $this->source,
                'key',
                300,
                function () use (&$reads): string {
                    ++$reads;

                    return 'user';
                },
            ));
        }

        $this->assertSame(2, $reads);
    }

    public function testLazyWriterPublicationIsNotRemembered(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $memoizedRepository = new Repository(new MemoizedStore('array', new Repository(new ArrayStore)));
        $writerRepository = new Repository(new ArrayStore);
        $reads = 0;

        for ($iteration = 0; $iteration < 2; ++$iteration) {
            $this->assertSame('user', $coordinator->fill(
                $memoizedRepository,
                $this->source,
                'key',
                300,
                function () use (&$reads): string {
                    ++$reads;

                    return 'user';
                },
                writeCache: fn (): CacheRepository => $writerRepository,
            ));
        }

        $this->assertSame(2, $reads);
    }

    public function testLazyWriterIsResolvedOnlyWhenPublishing(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $plainRepository = new Repository(new ArrayStore);
        $writerRepository = new Repository(new ArrayStore);
        $writerResolutions = 0;

        $this->assertSame('user', $coordinator->fill(
            $plainRepository,
            $this->source,
            'user',
            300,
            fn (): string => 'user',
            writeCache: function () use (&$writerResolutions, $writerRepository): CacheRepository {
                ++$writerResolutions;

                return $writerRepository;
            },
        ));

        $this->assertSame(1, $writerResolutions);
        $this->assertNull($plainRepository->getStore()->get('user'));
        $this->assertNotNull($writerRepository->getStore()->get('user'));

        $this->assertSame('user', $coordinator->fill(
            $writerRepository,
            $this->source,
            'user',
            300,
            fn () => throw new RuntimeException('The source must not be read on a cache hit.'),
            writeCache: function () use (&$writerResolutions, $writerRepository): CacheRepository {
                ++$writerResolutions;

                return $writerRepository;
            },
        ));

        $this->assertSame(1, $writerResolutions);
    }

    public function testNullIsNotPublishedWhenNullCachingIsDisabled(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $repository = new Repository(new ArrayStore);
        $reads = 0;

        for ($iteration = 0; $iteration < 2; ++$iteration) {
            $this->assertNull($coordinator->fill(
                $repository,
                $this->source,
                'missing',
                300,
                function () use (&$reads): null {
                    ++$reads;

                    return null;
                },
                cacheNull: false,
            ));
        }

        $this->assertSame(2, $reads);
        $this->assertNull($repository->getStore()->get('missing'));
    }

    public function testNonPublishingNullReadDoesNotRefreshTheLease(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $repository = Double::for(CacheRepository::class)->strict();
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $lock = Double::for(RefreshableLock::class)->strict();

        $repository->expects('get')->times(2)->with('key')->returns(null);
        $repository->expects('getStore')->returns($store);
        $repository->expects('put')->never();
        $store->expects('lock')->with(Argument::type('string'), 10)->returns($lock);
        $lock->expects('get')->with(Argument::type(Closure::class))->resolves(
            static fn (Closure $callback): mixed => $callback(),
        );
        $lock->expects('refresh')->never();

        $this->assertNull($coordinator->fill(
            $repository,
            $this->source,
            'key',
            300,
            fn (): null => null,
            cacheNull: false,
        ));
    }

    public function testFailedLockAcquisitionReadsWithoutPublishingOrResolvingWriter(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $repository = Double::for(CacheRepository::class)->strict();
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $lock = Double::for(RefreshableLock::class)->strict();
        $writerResolutions = 0;

        $repository->expects('get')->with('key')->returns(null);
        $repository->expects('getStore')->returns($store);
        $repository->expects('put')->never();
        $store->expects('lock')->with(Argument::type('string'), 10)->returns($lock);
        $lock->expects('get')->with(Argument::type(Closure::class))->returns(false);

        $this->assertSame('database', $coordinator->fill(
            $repository,
            $this->source,
            'key',
            300,
            fn (): string => 'database',
            writeCache: function () use (&$writerResolutions, $repository): CacheRepository {
                ++$writerResolutions;

                return $repository;
            },
        ));
        $this->assertSame(0, $writerResolutions);
    }

    public function testColdFillRefreshesAfterReadingAndBeforeResolvingWriterOrPublishing(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $repository = Double::for(CacheRepository::class)->strict();
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $lock = Double::for(RefreshableLock::class)->strict();
        $operations = [];

        $repository->expects('get')->times(2)->with('key')->returns(null);
        $repository->expects('getStore')->returns($store);
        $repository->expects('put')->with(
            'key',
            Argument::satisfies(static fn (mixed $value): bool => is_array($value)),
            300,
        )->resolves(function () use (&$operations): bool {
            $operations[] = 'put';

            return true;
        });
        $store->expects('lock')->with(Argument::type('string'), 10)->returns($lock);
        $lock->expects('get')->with(Argument::type(Closure::class))->resolves(
            static fn (Closure $callback): mixed => $callback(),
        );
        $lock->expects('refresh')->with(Argument::none())->resolves(
            function () use (&$operations): bool {
                $operations[] = 'refresh';

                return true;
            },
        );

        $this->assertSame('database', $coordinator->fill(
            $repository,
            $this->source,
            'key',
            300,
            function () use (&$operations): string {
                $operations[] = 'read';

                return 'database';
            },
            writeCache: function () use (&$operations, $repository): CacheRepository {
                $operations[] = 'writer';

                return $repository;
            },
        ));
        $this->assertSame(['read', 'refresh', 'writer', 'put'], $operations);
    }

    public function testColdFillThatLostItsLeaseReturnsTheReadValueWithoutPublishing(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $repository = Double::for(CacheRepository::class)->strict();
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $lock = Double::for(RefreshableLock::class)->strict();
        $operations = [];

        $repository->expects('get')->times(2)->with('key')->returns(null);
        $repository->expects('getStore')->returns($store);
        $repository->expects('put')->never();
        $store->expects('lock')->with(Argument::type('string'), 10)->returns($lock);
        $lock->expects('get')->with(Argument::type(Closure::class))->resolves(
            static fn (Closure $callback): mixed => $callback(),
        );
        $lock->expects('refresh')->with(Argument::none())->resolves(
            function () use (&$operations): bool {
                $operations[] = 'refresh';

                return false;
            },
        );

        $this->assertSame('database', $coordinator->fill(
            $repository,
            $this->source,
            'key',
            300,
            function () use (&$operations): string {
                $operations[] = 'read';

                return 'database';
            },
            writeCache: function () use (&$operations, $repository): CacheRepository {
                $operations[] = 'writer';

                return $repository;
            },
        ));
        $this->assertSame(['read', 'refresh'], $operations);
    }

    public function testFalseCallbackResultIsNotMistakenForFailedAcquisition(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $repository = Double::for(CacheRepository::class)->strict();
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $lock = Double::for(RefreshableLock::class)->strict();

        $repository->expects('get')->times(2)->with('key')->returns(null);
        $repository->expects('getStore')->returns($store);
        $repository->expects('put')->with(
            'key',
            Argument::satisfies(static fn (mixed $value): bool => is_array($value)),
            300,
        )->returns(true);
        $store->expects('lock')->with(Argument::type('string'), 10)->returns($lock);
        $lock->expects('get')->with(Argument::type(Closure::class))->resolves(
            static fn (Closure $callback): mixed => $callback(),
        );
        $lock->expects('refresh')->with(Argument::none())->returns(true);

        $reads = 0;
        $this->assertFalse($coordinator->fill(
            $repository,
            $this->source,
            'key',
            300,
            function () use (&$reads): false {
                ++$reads;

                return false;
            },
        ));
        $this->assertSame(1, $reads);
    }

    public function testFillPropagatesSourceFailureAndReleasesTheLock(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $repository = Double::for(CacheRepository::class)->strict();
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $lock = new CoordinatorTestLock;

        $repository->expects('get')->times(2)->with('key')->returns(null);
        $repository->expects('getStore')->returns($store);
        $repository->expects('put')->never();
        $store->expects('lock')->with(Argument::type('string'), 10)->returns($lock);

        try {
            $coordinator->fill(
                $repository,
                $this->source,
                'key',
                300,
                function (): never {
                    $this->assertFalse(array_any(CoroutineContext::captureFrom(), fn ($value) => $value instanceof ModelCacheFill));

                    throw new RuntimeException('source failure');
                },
            );

            $this->fail('Expected the source failure to be thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('source failure', $exception->getMessage());
        }

        $this->assertTrue($lock->released);
        $this->assertFalse(array_any((array) CoroutineContext::getContainer(), fn ($value) => $value instanceof ModelCacheFill));
    }

    public function testInvalidationUsesTheSameBoundedLockAndForgetsInsideIt(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $repository = Double::for(CacheRepository::class)->strict();
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $fillLock = Double::for(RefreshableLock::class)->strict();
        $invalidateLock = Double::for(RefreshableLock::class)->strict();
        $lockNames = [];

        $repository->expects('get')->with('a-very-long-data-key')->returns(null);
        $repository->expects('getStore')->times(2)->returns($store);
        $repository->expects('forget')->with('a-very-long-data-key')->returns(true);
        $store->expects('lock')->times(2)->resolves(
            function (string $name, int $seconds) use (&$lockNames, $fillLock, $invalidateLock): LockContract {
                $lockNames[] = [$name, $seconds];

                return count($lockNames) === 1 ? $fillLock : $invalidateLock;
            },
        );
        $fillLock->expects('get')->with(Argument::type(Closure::class))->returns(false);
        $invalidateLock->expects('betweenBlockedAttemptsSleepFor')->with(25);
        $invalidateLock->expects('block')->with(11, Argument::type(Closure::class))->resolves(
            static fn (int $seconds, Closure $callback): mixed => $callback(),
        );

        $this->assertSame('uncached', $coordinator->fill(
            $repository,
            $this->source,
            'a-very-long-data-key',
            300,
            fn (): string => 'uncached',
        ));
        $this->assertTrue($coordinator->invalidate($repository, 'a-very-long-data-key'));

        $this->assertSame($lockNames[0][0], $lockNames[1][0]);
        $this->assertSame(10, $lockNames[0][1]);
        $this->assertSame(10, $lockNames[1][1]);
        $this->assertNotSame('a-very-long-data-key', $lockNames[0][0]);
        $this->assertLessThanOrEqual(64, strlen($lockNames[0][0]));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFillPublicationAndInvalidationAreOrderedUnderTheSameLock(bool $stacked): void
    {
        $sourceRead = new Channel(1);
        $contention = new Channel(1);
        $store = new ContendedCoordinatorWorkerArrayStore($contention);
        $node = static fn (): Repository => new Repository($stacked
            ? new StackStore([new StackStoreProxy(new WorkerArrayStore, 3), $store])
            : $store);
        $repository = $node();
        $other = $node();
        $coordinator = new ModelCacheCoordinator($this->container, allowStackStores: $stacked);

        parallel([
            'fill' => function () use ($contention, $coordinator, $repository, $sourceRead): void {
                $coordinator->fill(
                    $repository,
                    $this->source,
                    'user:1',
                    300,
                    static function () use ($contention, $sourceRead): string {
                        $sourceRead->push(true);

                        if ($contention->pop(1) !== true) {
                            throw new RuntimeException('The invalidation did not contend with the fill lock.');
                        }

                        return 'user';
                    },
                );
            },
            'invalidate' => function () use ($coordinator, $other, $sourceRead): void {
                if ($sourceRead->pop(1) !== true) {
                    throw new RuntimeException('The fill did not reach its source read.');
                }

                $coordinator->invalidate($other, 'user:1');
            },
        ]);

        $this->assertSame(['put', 'forget'], $store->operations);
        $this->assertGreaterThan(0, $store->failedAcquisitions);
        $this->assertNull($other->get('user:1'));
        if ($stacked) {
            $this->assertNotNull($repository->get('user:1'));
            CarbonImmutable::withTestNow(CarbonImmutable::now()->addSeconds(4), function () use ($repository): void {
                $this->assertNull($repository->get('user:1'));
            });

            return;
        }
        $this->assertNull($repository->get('user:1'));
    }

    public function testInvalidationRetriesBriefLockCollisionAfterTwentyFiveMilliseconds(): void
    {
        Sleep::fake();

        $coordinator = new ModelCacheCoordinator($this->container);
        $repository = Double::for(CacheRepository::class)->strict();
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $lock = new CoordinatorTestLock(failFirstAcquisition: true);

        $repository->expects('getStore')->returns($store);
        $repository->expects('forget')->with('key')->returns(true);
        $store->expects('lock')->with(Argument::type('string'), 10)->returns($lock);

        $coordinator->invalidate($repository, 'key');

        Sleep::assertSlept(
            fn (CarbonInterval $duration): bool => (float) $duration->totalMilliseconds === 25.0,
        );
        Sleep::assertSleptTimes(1);
        $this->assertSame(2, $lock->acquisitionAttempts);
        $this->assertTrue($lock->released);
    }

    public function testInvalidationPropagatesLockTimeoutWithoutForgetting(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $repository = Double::for(CacheRepository::class)->strict();
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $lock = Double::for(RefreshableLock::class)->strict();

        $repository->expects('getStore')->returns($store);
        $repository->expects('forget')->never();
        $store->expects('lock')->with(Argument::type('string'), 10)->returns($lock);
        $lock->expects('betweenBlockedAttemptsSleepFor')->with(25);
        $lock->expects('block')->with(11, Argument::type(Closure::class))->throws(new LockTimeoutException);

        $this->expectException(LockTimeoutException::class);

        $coordinator->invalidate($repository, 'key');
    }

    public function testUnsupportedStoreIsRejectedOnlyAfterAMiss(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $seedRepository = new Repository(new ArrayStore);
        $coordinator->fill($seedRepository, $this->source, 'seed', 300, fn (): string => 'cached');
        $envelope = $seedRepository->getStore()->get('seed');

        $hitRepository = Double::for(CacheRepository::class)->strict();
        $hitRepository->expects('get')->with('key')->returns($envelope);
        $hitRepository->expects('getStore')->never();

        $this->assertSame('cached', $coordinator->fill(
            $hitRepository,
            $this->source,
            'key',
            300,
            fn () => throw new RuntimeException('The source must not be read on a cache hit.'),
        ));

        $missRepository = Double::for(CacheRepository::class)->strict();
        $unsupportedStore = Double::for(Store::class)->strict();
        $missRepository->expects('get')->with('key')->returns(null);
        $missRepository->expects('getStore')->returns($unsupportedStore);

        $this->expectExceptionMessageIsOrContains('does not provide atomic locks');

        $coordinator->fill($missRepository, $this->source, 'key', 300, fn (): string => 'database');
    }

    public function testStackAndFailoverTopologiesAreRejectedThroughDirectAndMemoizedStores(): void
    {
        $failoverStore = Double::for(FailoverStore::class)->strict();
        $failoverStore->expects('getRaw')->times(2)->with('key')->returns(null);
        $failoverStore->expects('getPrefix')->returns('');

        $stores = [
            'stack' => new StackStore([new ArrayStore]),
            'failover' => $failoverStore,
        ];

        foreach ($stores as $name => $store) {
            $repository = new Repository($store);

            foreach ([
                "direct {$name}" => $repository,
                "memoized {$name}" => new Repository(new MemoizedStore($name, $repository)),
            ] as $label => $candidate) {
                try {
                    (new ModelCacheCoordinator($this->container))->fill(
                        $candidate,
                        $this->source,
                        'key',
                        300,
                        fn (): string => 'database',
                    );
                } catch (UnsupportedModelCacheStoreException $exception) {
                    $this->assertStringContainsString(
                        'cannot guarantee that cached values and locks use the same backend',
                        $exception->getMessage(),
                        $label,
                    );

                    continue;
                }

                $this->fail("Expected {$label} to be rejected for coordinated model caching.");
            }
        }
    }

    public function testStackOptInRequiresCappedUpperStoresAndAStableBottom(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container, allowStackStores: true);
        foreach ([
            new StackStore([new ArrayStore, new ArrayStore]),
            new StackStore([new StackStoreProxy(new StackStore([new MemoizedStore('array', new Repository(new ArrayStore))]), 3), new ArrayStore]),
            new StackStore([new StackStoreProxy(new ArrayStore, 3), new StackStore([Double::for(FailoverStore::class)->strict()])]),
        ] as $store) {
            try {
                $coordinator->invalidate(new Repository($store), 'key');
                $this->fail('Expected unsupported topology to be rejected.');
            } catch (UnsupportedModelCacheStoreException $exception) {
                $this->assertStringContainsString('positive TTL cap', $exception->getMessage());
            }
        }
    }

    public function testNonRefreshableLockIsRejectedOnlyAfterAMiss(): void
    {
        $coordinator = new ModelCacheCoordinator($this->container);
        $repository = Double::for(CacheRepository::class)->strict();
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $lock = Double::for(LockContract::class)->strict();

        $repository->expects('get')->with('key')->returns(null);
        $repository->expects('getStore')->returns($store);
        $repository->expects('put')->never();
        $store->expects('lock')->with(Argument::type('string'), 10)->returns($lock);
        $lock->expects('get')->never();

        $this->expectExceptionMessageIsOrContains('does not provide refreshable atomic locks');

        $coordinator->fill($repository, $this->source, 'key', 300, fn (): string => 'database');
    }
}

class CoordinatorTestLock extends Lock implements RefreshableLock
{
    public int $acquisitionAttempts = 0;

    public bool $released = false;

    public function __construct(private readonly bool $failFirstAcquisition = false)
    {
        parent::__construct('model-cache', 10, 'owner');
    }

    public function acquire(): bool
    {
        ++$this->acquisitionAttempts;

        return ! $this->failFirstAcquisition || $this->acquisitionAttempts > 1;
    }

    public function release(): bool
    {
        $this->released = true;

        return true;
    }

    public function forceRelease(): void
    {
    }

    public function refresh(?int $seconds = null): bool
    {
        return true;
    }

    public function getRemainingLifetime(): ?float
    {
        return null;
    }

    protected function getCurrentOwner(): ?string
    {
        return $this->owner;
    }
}

class ContendedCoordinatorWorkerArrayStore extends WorkerArrayStore
{
    public int $failedAcquisitions = 0;

    /** @var list<string> */
    public array $operations = [];

    public function __construct(private readonly Channel $contention)
    {
        parent::__construct();
    }

    /**
     * Get a lock instance that reports failed acquisition attempts.
     */
    public function lock(string $name, int $seconds = 0, ?string $owner = null): ArrayLock
    {
        return new ContendedCoordinatorArrayLock($this, $name, $seconds, $owner);
    }

    /**
     * Record a failed acquisition attempt.
     */
    public function recordFailedAcquisition(): void
    {
        if (++$this->failedAcquisitions === 1) {
            $this->contention->push(true);
        }
    }

    protected function putCacheItem(string $key, array $item): void
    {
        $operation = $this->getLockRecords() === [] ? 'put-unlocked' : 'put';

        parent::putCacheItem($key, $item);

        $this->operations[] = $operation;
    }

    protected function forgetCacheItem(string $key): bool
    {
        $forgotten = parent::forgetCacheItem($key);

        $this->operations[] = 'forget';

        return $forgotten;
    }
}

class ContendedCoordinatorArrayLock extends ArrayLock
{
    public function __construct(
        private readonly ContendedCoordinatorWorkerArrayStore $instrumentedStore,
        string $name,
        int $seconds,
        ?string $owner = null,
    ) {
        parent::__construct($instrumentedStore, $name, $seconds, $owner);
    }

    /**
     * Attempt to acquire the lock.
     */
    public function acquire(): bool
    {
        $acquired = parent::acquire();

        if (! $acquired) {
            $this->instrumentedStore->recordFailedAcquisition();
        }

        return $acquired;
    }
}
