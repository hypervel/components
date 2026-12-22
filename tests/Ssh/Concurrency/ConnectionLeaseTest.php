<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Concurrency;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Limiters\RefreshableLease;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Ssh\Concurrency\ConnectionLease;
use Hypervel\Ssh\Exceptions\ConcurrencyLimitException;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;
use WeakReference;

use function array_shift;
use function gc_collect_cycles;
use function hrtime;

class ConnectionLeaseTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert leases are released in reverse acquisition order.
     */
    public function testReleaseReleasesHeldLeasesInReverseOrder(): void
    {
        $released = [];
        $lease = new ConnectionLease([
            new ConnectionLeaseTestLease('target', released: $released),
            new ConnectionLeaseTestLease('group', released: $released),
        ]);

        $lease->release();

        $this->assertSame(['group', 'target'], $released);
    }

    /**
     * Assert every lease releases before the first release failure is reported.
     */
    public function testReleaseAttemptsEveryLeaseAndPreservesTheFirstException(): void
    {
        $released = [];
        $targetException = new RuntimeException('target release failed');
        $groupException = new RuntimeException('group release failed');
        $lease = new ConnectionLease([
            new ConnectionLeaseTestLease('target', released: $released, releaseException: $targetException),
            new ConnectionLeaseTestLease('group', released: $released, releaseException: $groupException),
        ]);

        try {
            $lease->release();
            $this->fail('The first release exception was not reported.');
        } catch (RuntimeException $exception) {
            $this->assertSame($groupException, $exception);
        }

        $this->assertSame(['group', 'target'], $released);
    }

    /**
     * Assert a lease aggregate releases at most once.
     */
    public function testReleaseIsIdempotent(): void
    {
        $heldLease = new ConnectionLeaseTestLease('target');
        $lease = new ConnectionLease([$heldLease]);

        $lease->release();
        $lease->release();

        $this->assertSame(1, $heldLease->releaseAttempts);
    }

    /**
     * Assert empty leases report that they hold no underlying leases.
     */
    public function testHasLeasesReflectsWhetherAnyLeasesAreHeld(): void
    {
        $this->assertFalse(ConnectionLease::empty()->hasLeases());

        $this->assertTrue((new ConnectionLease([
            new ConnectionLeaseTestLease('target'),
        ]))->hasLeases());
    }

    public function testCheckoutOnlyRenewsWhenItsBudgetNeedsIt(): void
    {
        $slot = Double::for(RefreshableLease::class)->strict();
        $slot->expects('refresh')->with(null)->times(1)->returns(true);
        $lease = new ConnectionLease([$slot], hrtime(true) / 1e9 + 10, 60);

        $lease->ensureRemaining(1);
        $slot->unused();
        $lease->ensureRemaining(20);
        $lease->ensureRemaining(20);
    }

    /**
     * Assert a failed refresh marks the aggregate lease as lost.
     */
    public function testFailedRefreshMarksLeaseAsLost(): void
    {
        $lease = new ConnectionLease([
            new ConnectionLeaseTestLease('target'),
            new ConnectionLeaseTestLease('group', refreshes: [false]),
        ]);

        $this->assertFalse($lease->refresh());
        $this->assertTrue($lease->lost());
    }

    /**
     * Assert remaining lifetime reports the soonest finite held lease lifetime.
     */
    public function testRemainingLifetimeReturnsMinimumFiniteLifetime(): void
    {
        $lease = new ConnectionLease([
            new ConnectionLeaseTestLease('target', lifetime: 42.0),
            new ConnectionLeaseTestLease('group', lifetime: 12.0),
            new ConnectionLeaseTestLease('permanent', lifetime: null),
        ]);

        $this->assertSame(12.0, $lease->getRemainingLifetime());
        $this->assertNull(ConnectionLease::empty()->getRemainingLifetime());
    }

    /**
     * Assert lost leases fail later operations.
     */
    public function testEnsureActiveThrowsWhenLeaseWasLost(): void
    {
        $lease = new ConnectionLease([
            new ConnectionLeaseTestLease('target', refreshes: [false]),
        ]);
        $lease->refresh();

        $this->expectException(ConcurrencyLimitException::class);

        $lease->ensureActive();
    }

    /**
     * Assert heartbeat refresh loss triggers the lost callback.
     */
    public function testStartRefreshingRefreshesAndCallsLostCallback(): void
    {
        $called = false;
        $callbackCompleted = new Channel(1);
        $heldLease = new ConnectionLeaseTestLease('target', refreshes: [false]);
        $lease = new ConnectionLease([$heldLease]);

        try {
            $lease->startRefreshing(1, function () use (&$called, $callbackCompleted): void {
                $called = true;
                $callbackCompleted->push(true);
            });

            $this->assertTrue($callbackCompleted->pop(2));
            $this->assertTrue($called);
            $this->assertTrue($lease->lost());
            $this->assertSame(1, $heldLease->refreshAttempts);
        } finally {
            $lease->release();
        }
    }

    /**
     * Assert release wakes and drains a long-waiting refresher.
     */
    public function testReleaseDrainsLongWaitingRefresherAndCapturedCallbackState(): void
    {
        $captured = new stdClass;
        $capturedReference = WeakReference::create($captured);
        $heldLease = new ConnectionLeaseTestLease('target');
        $lease = new ConnectionLease([$heldLease]);

        try {
            $lease->startRefreshing(30, static function () use ($captured): void {
                $captured->callbackInvoked = true;
            });
            unset($captured);
        } finally {
            $lease->release();
        }

        Coroutine::sleep(0.001);
        gc_collect_cycles();

        $this->assertNull($capturedReference->get());
        $this->assertSame(1, $heldLease->releaseAttempts);
        $this->assertSame(0, $heldLease->refreshAttempts);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCanceledReleaseWaitsForRefresherThenReleasesAllLeases(bool $throwException): void
    {
        $refreshStarted = new Channel(1);
        $finishRefresh = new Channel(1);
        $completed = new Channel(1);
        $held = new ConnectionLeaseTestLease('target', refreshUsing: function () use ($refreshStarted, $finishRefresh): bool {
            $refreshStarted->push(true);
            $finishRefresh->pop();

            return true;
        });
        $lease = new ConnectionLease([$held]);
        $child = null;
        try {
            $lease->startRefreshing(1);
            $this->assertTrue($refreshStarted->pop(2));
            $child = Coroutine::create(function () use ($lease, $completed): void {
                $failure = null;
                try {
                    $lease->release();
                } catch (Throwable $exception) {
                    $failure = $exception;
                }
                $completed->push($failure);
            });
            EngineCoroutine::cancelById($child, $throwException);
            $this->assertSame(0, $completed->length());
            $this->assertSame(0, $held->releaseAttempts);
            $finishRefresh->close();
            $this->assertInstanceOf(CanceledException::class, $completed->pop(2));
            $this->assertSame(1, $held->releaseAttempts);
            $lease->release();
            $this->assertSame(1, $held->releaseAttempts);
        } finally {
            $finishRefresh->close();
            if ($child !== null) {
                Coroutine::join([$child]);
            }
            $lease->release();
        }
    }

    /**
     * Assert stopping joins an in-progress refresh without releasing its leases.
     */
    public function testStopRefreshingStabilizesLossWithoutReleasingHeldLeases(): void
    {
        $refreshStarted = new Channel(1);
        $finishRefresh = new Channel(1);
        $stopCompleted = new Channel(1);
        $released = [];
        $heldLease = new ConnectionLeaseTestLease(
            'target',
            released: $released,
            refreshUsing: function () use ($refreshStarted, $finishRefresh): bool {
                $refreshStarted->push(true);
                $finishRefresh->pop();

                return false;
            },
        );
        $lease = new ConnectionLease([$heldLease]);

        try {
            $lease->startRefreshing(1);
            $this->assertTrue($refreshStarted->pop(2));

            Coroutine::create(function () use ($lease, $stopCompleted): void {
                $lease->stopRefreshing();
                $stopCompleted->push(true);
            });
            Coroutine::sleep(0.001);

            $this->assertSame([], $released);

            $finishRefresh->push(true);

            $this->assertTrue($stopCompleted->pop(1));
            $this->assertTrue($lease->lost());
            $this->assertSame([], $released);
            $lease->stopRefreshing();
            $lease->startRefreshing(1, function (): void {
                $this->fail('A stopped aggregate must not restart its refresher.');
            });
            Coroutine::sleep(0.001);

            $this->assertSame(1, $heldLease->refreshAttempts);

            $lease->release();

            $this->assertSame(['target'], $released);
        } finally {
            $finishRefresh->push(true, 0.001);
            $lease->release();
            $stopCompleted->pop(0.001);
        }
    }

    /**
     * Assert stopping before refresh starts prevents later refresher work.
     */
    public function testStopRefreshingBeforeStartPreventsRefresherCreation(): void
    {
        $heldLease = new ConnectionLeaseTestLease('target');
        $lease = new ConnectionLease([$heldLease]);

        $lease->stopRefreshing();
        $lease->startRefreshing(1, function (): void {
            $this->fail('A stopped aggregate must not start its refresher.');
        });
        $lease->release();

        $this->assertSame(0, $heldLease->refreshAttempts);
        $this->assertSame(1, $heldLease->releaseAttempts);
        $this->assertNull((new ReflectionProperty($lease, 'refreshCoroutineId'))->getValue($lease));
    }

    #[TestWith(['resume'])]
    #[TestWith(['cancel refresher'])]
    #[TestWith(['cancel caller'])]
    public function testCheckoutWaitsForRenewalDuringStartupReporting(string $action): void
    {
        $slot = new ConnectionLeaseTestLease('target');
        $lease = new ConnectionLease([$slot]);
        $handler = Double::for(ExceptionHandler::class)->strict();
        Container::getInstance()->instance(ExceptionHandler::class, $handler);
        $report = new Channel(1);
        $handler->expects('report')->resolves(static function () use ($report, &$child): void {
            $child = Coroutine::id();
            $report->pop();
        });
        Coroutine::afterCreated(static fn () => throw new RuntimeException('hook failed'));

        $outcome = null;
        $owner = EngineCoroutine::create(static function () use ($lease, &$outcome): void {
            try {
                $lease->startRefreshing(30);
                $lease->ensureActive();
                $outcome = true;
            } catch (Throwable $exception) {
                $outcome = $exception;
            } finally {
                $lease->release();
            }
        });

        try {
            $this->assertNull($outcome);

            if ($action === 'cancel refresher') {
                EngineCoroutine::cancelById($child, throwException: true);
            } else {
                if ($action === 'cancel caller') {
                    EngineCoroutine::cancelById($owner->getId(), throwException: true);
                    $this->assertSame(0, $slot->releaseAttempts);
                }

                $report->push(true);
            }
        } finally {
            $report->close();
            Coroutine::join([$owner->getId()], 1);
        }

        match ($action) {
            'cancel caller' => $this->assertInstanceOf(CanceledException::class, $outcome),
            'cancel refresher' => $this->assertInstanceOf(ConcurrencyLimitException::class, $outcome),
            'resume' => $this->assertTrue($outcome),
        };
        $this->assertFalse(Coroutine::exists($child));
        $this->assertSame(1, $slot->releaseAttempts);
    }

    public function testInterruptedRefreshDelayNotifiesTheOwnerOfLeaseLoss(): void
    {
        $lease = new ConnectionLease([new ConnectionLeaseTestLease('target')]);
        Coroutine::afterCreated(static function () use (&$child): void {
            $child = Coroutine::id();
        });
        $notified = false;

        try {
            $lease->startRefreshing(30, static function () use (&$notified): void {
                $notified = true;
            });
            EngineCoroutine::cancelById($child);
        } finally {
            $lease->release();
        }

        $this->assertTrue($notified);
        $this->assertTrue($lease->lost());
    }

    /**
     * Assert a thrown refresh marks loss, notifies once, and reports the original exception.
     */
    public function testThrownRefreshMarksLossNotifiesOnceAndReportsOriginalException(): void
    {
        $previousContainer = Container::getInstance();
        $container = new Container;
        $reported = new Channel(1);
        $refreshException = new RuntimeException('refresh failed');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')
            ->with(Argument::same($refreshException))
            ->resolves(function (Throwable $exception) use ($reported): void {
                $reported->push($exception);
            });
        $container->instance(ExceptionHandler::class, $handler);
        Container::setInstance($container);

        try {
            $lostCalls = 0;
            $heldLease = new ConnectionLeaseTestLease(
                'target',
                refreshUsing: static function () use ($refreshException): bool {
                    throw $refreshException;
                },
            );
            $lease = new ConnectionLease([$heldLease]);

            $lease->startRefreshing(1, function () use (&$lostCalls): void {
                ++$lostCalls;
            });

            $this->assertSame($refreshException, $reported->pop(2));
            $this->assertTrue($lease->lost());
            $this->assertSame(1, $lostCalls);
        } finally {
            $lease->release();
            Container::setInstance($previousContainer);
        }
    }

    /**
     * Assert stopping waits for a yielding loss callback to finish.
     */
    public function testStopRefreshingJoinsLostCallbackBeforeReturning(): void
    {
        $callbackStarted = new Channel(1);
        $finishCallback = new Channel(1);
        $stopCompleted = new Channel(1);
        $order = [];
        $heldLease = new ConnectionLeaseTestLease('target', refreshes: [false]);
        $lease = new ConnectionLease([$heldLease]);

        try {
            $lease->startRefreshing(1, function () use ($callbackStarted, $finishCallback, &$order): void {
                $order[] = 'callback-start';
                $callbackStarted->push(true);
                $finishCallback->pop();
                $order[] = 'callback-end';
            });
            $this->assertTrue($callbackStarted->pop(2));

            Coroutine::create(function () use ($lease, $stopCompleted, &$order): void {
                $lease->stopRefreshing();
                $order[] = 'stop-returned';
                $stopCompleted->push(true);
            });
            Coroutine::sleep(0.001);

            $this->assertSame(['callback-start'], $order);
            $this->assertFalse($stopCompleted->pop(0.001));

            $finishCallback->push(true);

            $this->assertTrue($stopCompleted->pop(1));
            $this->assertSame(['callback-start', 'callback-end', 'stop-returned'], $order);
        } finally {
            $finishCallback->push(true, 0.001);
            $lease->release();
            $stopCompleted->pop(0.001);
        }
    }

    /**
     * Assert empty leases do not start heartbeat work.
     */
    public function testEmptyLeaseDoesNotRefreshOrFail(): void
    {
        $lease = ConnectionLease::empty();
        $lease->startRefreshing(5, function (): void {
            $this->fail('Empty leases should not start a refresher.');
        });

        $lease->release();

        $this->assertFalse($lease->lost());
        $this->assertNull((new ReflectionProperty($lease, 'refreshCoroutineId'))->getValue($lease));
    }
}

class ConnectionLeaseTestLease implements RefreshableLease
{
    public int $refreshAttempts = 0;

    public int $releaseAttempts = 0;

    /**
     * @var array<int, string>
     */
    protected array $released;

    /**
     * @param array<int, bool> $refreshes
     * @param array<int, string> $released
     */
    public function __construct(
        protected string $owner,
        protected array $refreshes = [true],
        protected ?float $lifetime = 60.0,
        array &$released = [],
        protected ?Throwable $releaseException = null,
        protected ?Closure $refreshUsing = null,
    ) {
        $this->released = &$released;
    }

    /**
     * Release the held test slot.
     */
    public function release(): bool
    {
        ++$this->releaseAttempts;
        $this->released[] = $this->owner;

        if ($this->releaseException !== null) {
            throw $this->releaseException;
        }

        return true;
    }

    /**
     * Get the owner identifier of this lease.
     */
    public function owner(): string
    {
        return $this->owner;
    }

    /**
     * Refresh the held test slot.
     */
    public function refresh(?int $seconds = null): bool
    {
        ++$this->refreshAttempts;

        if ($this->refreshUsing !== null) {
            return ($this->refreshUsing)($seconds);
        }

        return array_shift($this->refreshes) ?? true;
    }

    /**
     * Get the fake remaining lifetime.
     */
    public function getRemainingLifetime(): ?float
    {
        return $this->lifetime;
    }
}
