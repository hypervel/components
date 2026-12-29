<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use BadMethodCallException;
use DateInterval;
use DateTimeImmutable;
use Error;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Limiters\ConcurrencyLimiter;
use Hypervel\Cache\Lock;
use Hypervel\Cache\Repository;
use Hypervel\Contracts\Cache\Lock as LockContract;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Limiters\LimiterTimeoutException;
use Hypervel\Contracts\Limiters\RefreshableLease;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Sleep;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function is_callable;
use function range;

class ConcurrencyLimiterTest extends TestCase
{
    use VerifiesDoubles;

    protected Repository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = new Repository(new ArrayStore);
    }

    public function testItLocksTasksWhenNoSlotAvailable(): void
    {
        $store = [];

        foreach (range(1, 2) as $i) {
            (new ConcurrencyLimiterMockThatDoesntRelease($this->repository->getStore(), 'key', 2, 5))->block(2, function () use (&$store, $i) {
                $store[] = $i;
            });
        }

        try {
            (new ConcurrencyLimiterMockThatDoesntRelease($this->repository->getStore(), 'key', 2, 5))->block(0, function () use (&$store) {
                $store[] = 3;
            });
        } catch (Throwable $e) {
            $this->assertInstanceOf(LimiterTimeoutException::class, $e);
        }

        (new ConcurrencyLimiterMockThatDoesntRelease($this->repository->getStore(), 'other_key', 2, 5))->block(2, function () use (&$store) {
            $store[] = 4;
        });

        $this->assertEquals([1, 2, 4], $store);
    }

    public function testItReleasesLockAfterTaskFinishes(): void
    {
        $store = [];

        foreach (range(1, 4) as $i) {
            (new ConcurrencyLimiter($this->repository->getStore(), 'key', 2, 5))->block(2, function () use (&$store, $i) {
                $store[] = $i;
            });
        }

        $this->assertEquals([1, 2, 3, 4], $store);
    }

    public function testItReleasesLockIfTaskTookTooLong(): void
    {
        Sleep::fake(syncWithCarbon: true);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->startOfSecond());

        $store = [];

        $lock = new ConcurrencyLimiterMockThatDoesntRelease($this->repository->getStore(), 'key', 1, 1);

        $lock->block(2, function () use (&$store) {
            $store[] = 1;
        });

        try {
            $lock->block(0, function () use (&$store) {
                $store[] = 2;
            });
        } catch (Throwable $e) {
            $this->assertInstanceOf(LimiterTimeoutException::class, $e);
        }

        Sleep::usleep(1_200_000);

        $lock->block(0, function () use (&$store) {
            $store[] = 3;
        });

        $this->assertEquals([1, 3], $store);
    }

    public function testItFailsImmediatelyOrRetriesForAWhileBasedOnAGivenTimeout(): void
    {
        Sleep::fake(syncWithCarbon: true);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->startOfSecond());

        $store = [];

        $lock = new ConcurrencyLimiterMockThatDoesntRelease($this->repository->getStore(), 'key', 1, 2);

        $lock->block(2, function () use (&$store) {
            $store[] = 1;
        });

        try {
            $lock->block(0, function () use (&$store) {
                $store[] = 2;
            });
        } catch (Throwable $e) {
            $this->assertInstanceOf(LimiterTimeoutException::class, $e);
        }

        $lock->block(3, function () use (&$store) {
            $store[] = 3;
        });

        $this->assertEquals([1, 3], $store);
    }

    public function testItFailsAfterRetryTimeout(): void
    {
        Sleep::fake(syncWithCarbon: true);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->startOfSecond());

        $store = [];

        $lock = new ConcurrencyLimiterMockThatDoesntRelease($this->repository->getStore(), 'key', 1, 10);

        $lock->block(2, function () use (&$store) {
            $store[] = 1;
        });

        try {
            $lock->block(2, function () use (&$store) {
                $store[] = 2;
            });
        } catch (Throwable $e) {
            $this->assertInstanceOf(LimiterTimeoutException::class, $e);
        }

        $this->assertEquals([1], $store);
    }

    public function testRetryTimeoutRespectsFakedSleep(): void
    {
        Sleep::fake(syncWithCarbon: true);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->startOfSecond());

        $lock = new ConcurrencyLimiterMockThatDoesntRelease($this->repository->getStore(), 'key', 1, 10);

        $lock->block(2, fn () => null);

        try {
            $lock->block(2, fn () => null, 500);
            $this->fail('Expected LimiterTimeoutException.');
        } catch (LimiterTimeoutException) {
            // 2s timeout / 500ms faked sleeps advancing Carbon
            Sleep::assertSleptTimes(4);
        } finally {
            Sleep::fake(false);
            CarbonImmutable::setTestNow();
        }
    }

    public function testBlockCanAcquireAtTheDeadlineWithAShorterFinalSleep(): void
    {
        Sleep::fake(syncWithCarbon: true);
        CarbonImmutable::setTestNow(CarbonImmutable::now());
        $limiter = new ConcurrencyLimiter($this->repository->getStore(), 'key', 1, 2);
        $limiter->block(0);

        $this->assertTrue($limiter->block(2, sleep: 750));

        Sleep::assertSequence([
            Sleep::for(750)->milliseconds(),
            Sleep::for(750)->milliseconds(),
            Sleep::for(500)->milliseconds(),
        ]);
    }

    public function testItReleasesIfErrorIsThrown(): void
    {
        $store = [];

        $lock = new ConcurrencyLimiter($this->repository->getStore(), 'key', 1, 5);

        try {
            $lock->block(1, function () {
                throw new Error;
            });
        } catch (Error) {
        }

        $lock = new ConcurrencyLimiter($this->repository->getStore(), 'key', 1, 5);
        $lock->block(1, function () use (&$store) {
            $store[] = 1;
        });

        $this->assertEquals([1], $store);
    }

    public function testBlockPreservesCallbackFailureWhenReleaseAlsoFails(): void
    {
        $lock = null;
        $store = $this->failingReleaseStore($lock);
        $limiter = new ConcurrencyLimiter($store, 'key', 1, 5);

        try {
            $limiter->block(0, fn () => throw new RuntimeException('callback failure'));

            $this->fail('Expected the callback failure to be thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('callback failure', $exception->getMessage());
        }

        $this->assertTrue($lock?->released);
    }

    public function testBlockPropagatesReleaseFailureAfterSuccessfulCallback(): void
    {
        $limiter = new ConcurrencyLimiter($this->failingReleaseStore(), 'key', 1, 5);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('release failure');

        $limiter->block(0, fn (): string => 'result');
    }

    public function testBlockPreservesCallbackCancellationWhenReleaseIsCanceled(): void
    {
        $callbackCancellation = new CanceledException('callback canceled');
        $limiter = new ConcurrencyLimiter(
            $this->failingReleaseStore(releaseFailure: new CanceledException('release canceled')),
            'key',
            1,
            5,
        );

        try {
            $limiter->block(0, fn () => throw $callbackCancellation);
            $this->fail('Expected the callback cancellation to be thrown.');
        } catch (CanceledException $exception) {
            $this->assertSame($callbackCancellation, $exception);
        }
    }

    #[TestWith([false], 'direct cancellation')]
    #[TestWith([true], 'cleanup wraps cancellation')]
    public function testBlockReleaseCancellationSupersedesOrdinaryCallbackFailure(bool $wrapped): void
    {
        $releaseCancellation = new CanceledException('release canceled');

        if ($wrapped) {
            $releaseCancellation = new RuntimeException('Release cleanup failed.', previous: $releaseCancellation);
        }

        $limiter = new ConcurrencyLimiter(
            $this->failingReleaseStore(releaseFailure: $releaseCancellation),
            'key',
            1,
            5,
        );

        try {
            $limiter->block(0, fn () => throw new RuntimeException('callback failure'));
            $this->fail('Expected the release cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($releaseCancellation, $exception);
        }
    }

    public function testNumericSuffixDoesNotCollideWithAnotherFunnelsSlot(): void
    {
        $reports = $this->repository->funnel('reports')->limit(11)->block(0);
        foreach (range(1, 11) as $slot) {
            $reports->acquire();
        }

        $this->assertTrue($this->repository->funnel('reports1')->limit(1)->block(0)->acquire()->release());
    }

    public function testFunnelMethodOnRepository(): void
    {
        $store = [];

        $result = $this->repository->funnel('test-funnel')
            ->limit(2)
            ->releaseAfter(5)
            ->block(2)
            ->then(function () use (&$store) {
                $store[] = 1;

                return 'ok';
            });

        $this->assertEquals([1], $store);
        $this->assertSame('ok', $result);
    }

    public function testFunnelMethodAcceptsBackedEnum(): void
    {
        $store = [];

        $result = $this->repository->funnel(ConcurrencyLimiterBackedEnum::TestFunnel)
            ->limit(2)
            ->releaseAfter(5)
            ->block(2)
            ->then(function () use (&$store) {
                $store[] = 1;

                return 'ok';
            });

        $this->assertEquals([1], $store);
        $this->assertSame('ok', $result);
    }

    public function testFunnelMethodAcceptsUnitEnum(): void
    {
        $store = [];

        $result = $this->repository->funnel(ConcurrencyLimiterUnitEnum::TestFunnel)
            ->limit(2)
            ->releaseAfter(5)
            ->block(2)
            ->then(function () use (&$store) {
                $store[] = 1;

                return 'ok';
            });

        $this->assertEquals([1], $store);
        $this->assertSame('ok', $result);
    }

    public function testFunnelBackedEnumSharesKeyWithStringEquivalent(): void
    {
        // Fill all slots using the backed enum's string value
        foreach (range(1, 2) as $i) {
            (new ConcurrencyLimiterMockThatDoesntRelease($this->repository->getStore(), 'test-funnel', 2, 5))->block(2, function () {
            });
        }

        // Try to acquire via the BackedEnum — should conflict with the string key
        $result = $this->repository->funnel(ConcurrencyLimiterBackedEnum::TestFunnel)
            ->limit(2)
            ->releaseAfter(5)
            ->block(0)
            ->then(
                function () {
                    return 'success';
                },
                function () {
                    return 'failed';
                }
            );

        $this->assertSame('failed', $result);
    }

    public function testFunnelIntegerBackedEnumSharesKeyWithStringEquivalent(): void
    {
        (new ConcurrencyLimiterMockThatDoesntRelease($this->repository->getStore(), '0', 1, 5))->block(2, function () {
        });

        $result = $this->repository->funnel(ConcurrencyLimiterIntegerBackedEnum::Zero)
            ->limit(1)
            ->releaseAfter(5)
            ->block(0)
            ->then(
                fn () => 'success',
                fn () => 'failed'
            );

        $this->assertSame('failed', $result);
    }

    public function testFunnelThrowsExceptionWhenStoreDoesNotSupportLocks(): void
    {
        $store = $this->createStub(Store::class);
        $repository = new Repository($store);

        $this->assertNotInstanceOf(LockProvider::class, $store);

        $this->expectExceptionObject(new BadMethodCallException('This cache store does not support locks.'));

        $repository->funnel('test');
    }

    public function testFunnelWithFailureCallback(): void
    {
        $store = [];

        // Fill all slots without releasing
        foreach (range(1, 2) as $i) {
            (new ConcurrencyLimiterMockThatDoesntRelease($this->repository->getStore(), 'funnel-key', 2, 5))->block(2, function () use (&$store, $i) {
                $store[] = $i;
            });
        }

        // Try to acquire when all slots are full
        $result = $this->repository->funnel('funnel-key')
            ->limit(2)
            ->releaseAfter(5)
            ->block(0)
            ->then(
                function () use (&$store) {
                    $store[] = 'success';
                },
                function ($e) use (&$store) {
                    $this->assertInstanceOf(LimiterTimeoutException::class, $e);
                    $store[] = 'failed';

                    return 'failure-result';
                }
            );

        $this->assertEquals([1, 2, 'failed'], $store);
        $this->assertSame('failure-result', $result);
    }

    public function testFunnelAcquireReturnsLease(): void
    {
        $lease = $this->repository->funnel('lease-key')
            ->limit(1)
            ->releaseAfter(5)
            ->block(0)
            ->acquire();

        try {
            $this->assertInstanceOf(RefreshableLease::class, $lease);
            $this->assertNotEmpty($lease->owner());
        } finally {
            $lease->release();
        }
    }

    public function testFunnelLeaseReleasesSlot(): void
    {
        $lease = $this->repository->funnel('lease-release-key')
            ->limit(1)
            ->releaseAfter(5)
            ->block(0)
            ->acquire();

        $this->assertTrue($lease->release());

        $result = $this->repository->funnel('lease-release-key')
            ->limit(1)
            ->releaseAfter(5)
            ->block(0)
            ->then(fn () => 'acquired');

        $this->assertSame('acquired', $result);
    }

    public function testFunnelDoesNotRouteCallbackTimeoutExceptionToFailureCallback(): void
    {
        $failureCalled = false;

        try {
            $this->repository->funnel('callback-exception')
                ->limit(1)
                ->releaseAfter(5)
                ->block(0)
                ->then(
                    function () {
                        throw new LimiterTimeoutException;
                    },
                    function () use (&$failureCalled) {
                        $failureCalled = true;
                    }
                );

            $this->fail('Expected LimiterTimeoutException was not thrown.');
        } catch (LimiterTimeoutException) {
        }

        $this->assertFalse($failureCalled);
    }

    public function testFunnelPreservesCallbackFailureWhenReleaseAlsoFails(): void
    {
        $lock = null;
        $store = $this->failingReleaseStore($lock);
        $repository = new Repository($store);

        try {
            $repository->funnel('key')
                ->limit(1)
                ->block(0)
                ->then(fn () => throw new RuntimeException('callback failure'));

            $this->fail('Expected the callback failure to be thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('callback failure', $exception->getMessage());
        }

        $this->assertTrue($lock?->released);
    }

    public function testFunnelPropagatesReleaseFailureAfterSuccessfulCallback(): void
    {
        $repository = new Repository($this->failingReleaseStore());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('release failure');

        $repository->funnel('key')
            ->limit(1)
            ->block(0)
            ->then(fn (): string => 'result');
    }

    public function testFunnelPreservesCallbackCancellationWhenReleaseIsCanceled(): void
    {
        $callbackCancellation = new CanceledException('callback canceled');
        $repository = new Repository(
            $this->failingReleaseStore(releaseFailure: new CanceledException('release canceled'))
        );

        try {
            $repository->funnel('key')
                ->limit(1)
                ->block(0)
                ->then(fn () => throw $callbackCancellation);
            $this->fail('Expected the callback cancellation to be thrown.');
        } catch (CanceledException $exception) {
            $this->assertSame($callbackCancellation, $exception);
        }
    }

    #[TestWith([false], 'direct cancellation')]
    #[TestWith([true], 'cleanup wraps cancellation')]
    public function testFunnelReleaseCancellationSupersedesOrdinaryCallbackFailure(bool $wrapped): void
    {
        $releaseCancellation = new CanceledException('release canceled');

        if ($wrapped) {
            $releaseCancellation = new RuntimeException('Release cleanup failed.', previous: $releaseCancellation);
        }

        $repository = new Repository($this->failingReleaseStore(releaseFailure: $releaseCancellation));

        try {
            $repository->funnel('key')
                ->limit(1)
                ->block(0)
                ->then(fn () => throw new RuntimeException('callback failure'));
            $this->fail('Expected the release cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($releaseCancellation, $exception);
        }
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    public function testFunnelWithoutSlotsFailsImmediately(int $limit): void
    {
        Sleep::fake(syncWithCarbon: true);

        $store = Double::for(Store::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);

        $result = (new Repository($store))->funnel('empty')
            ->limit($limit)
            ->block(2)
            ->then(fn () => $this->fail('No slot is available.'), fn () => 'failed');

        $this->assertSame('failed', $result);
        Sleep::assertNeverSlept();
    }

    public function testFunnelRejectsZeroPollingIntervalEvenWithAFreeSlot(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repository->funnel('test')->limit(1)->sleep(0)->acquire();
    }

    public function testNegativeSlotLifetimeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repository->funnel('test')->limit(1)->releaseAfter(-1)->acquire();
    }

    public function testReleaseAfterAcceptsDateInterval(): void
    {
        $store = [];

        $result = $this->repository->funnel('test')
            ->limit(2)
            ->releaseAfter(new DateInterval('PT5S'))
            ->block(2)
            ->then(function () use (&$store) {
                $store[] = 1;

                return 'ok';
            });

        $this->assertEquals([1], $store);
        $this->assertSame('ok', $result);
    }

    public function testReleaseAfterAcceptsDateTime(): void
    {
        $store = [];

        $result = $this->repository->funnel('test')
            ->limit(2)
            ->releaseAfter((new DateTimeImmutable)->modify('+5 seconds'))
            ->block(2)
            ->then(function () use (&$store) {
                $store[] = 1;

                return 'ok';
            });

        $this->assertEquals([1], $store);
        $this->assertSame('ok', $result);
    }

    /**
     * Create a lock-capable store whose leases fail during release.
     */
    protected function failingReleaseStore(
        ?LimiterFailingReleaseLock &$lock = null,
        ?Throwable $releaseFailure = null,
    ): Store&LockProvider {
        $store = Double::for(Store::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $store->allows('lock')
            ->resolves(function (string $name, int $seconds, ?string $owner) use (&$lock, $releaseFailure): LockContract {
                return $lock = new LimiterFailingReleaseLock($name, $seconds, $owner, $releaseFailure);
            });

        return $store;
    }
}

class ConcurrencyLimiterMockThatDoesntRelease extends ConcurrencyLimiter
{
    public function block(int $timeout, ?callable $callback = null, int $sleep = 250): mixed
    {
        $this->acquire($timeout, $sleep);

        if (is_callable($callback)) {
            return $callback();
        }

        return true;
    }
}

class LimiterFailingReleaseLock extends Lock
{
    public bool $released = false;

    public function __construct(
        string $name,
        int $seconds,
        ?string $owner,
        protected ?Throwable $releaseFailure = null,
    ) {
        parent::__construct($name, $seconds, $owner);
    }

    public function acquire(): bool
    {
        return true;
    }

    public function release(): bool
    {
        $this->released = true;

        throw $this->releaseFailure ?? new RuntimeException('release failure');
    }

    public function forceRelease(): void
    {
    }

    protected function getCurrentOwner(): ?string
    {
        return $this->owner;
    }
}

enum ConcurrencyLimiterBackedEnum: string
{
    case TestFunnel = 'test-funnel';
}

enum ConcurrencyLimiterIntegerBackedEnum: int
{
    case Zero = 0;
}

enum ConcurrencyLimiterUnitEnum
{
    case TestFunnel;
}
