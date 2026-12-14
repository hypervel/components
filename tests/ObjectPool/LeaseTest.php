<?php

declare(strict_types=1);

namespace Hypervel\Tests\ObjectPool;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\ObjectPool\ObjectPool as ObjectPoolContract;
use Hypervel\ObjectPool\CallbackObjectPool;
use Hypervel\ObjectPool\Lease;
use Hypervel\ObjectPool\PoolOptions;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function gc_collect_cycles;

class LeaseTest extends TestCase
{
    use VerifiesDoubles;

    /** @var list<CallbackObjectPool> */
    private array $pools = [];

    protected function tearDownInCoroutine(): void
    {
        foreach ($this->pools as $pool) {
            $pool->close();
        }
    }

    public function testGetAndReleaseFinalizeExactlyOnce(): void
    {
        $pool = $this->pool();
        $object = $pool->borrow();
        $lease = new Lease($pool, $object);

        $this->assertSame($object, $lease->get());

        $lease->release();
        $lease->release();

        $this->assertSame(0, $pool->getBorrowedCount());
        $this->assertSame(1, $pool->getIdleCount());
    }

    public function testGetRejectsAReleasedLease(): void
    {
        $pool = $this->pool();
        $lease = new Lease($pool, $pool->borrow());
        $lease->release();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('The pool lease has already been finalized.');

        $lease->get();
    }

    public function testReleaseCallbackRunsBeforeTheObjectReturnsToThePool(): void
    {
        $pool = $this->pool();
        $object = $pool->borrow();
        $callbackObject = null;
        $borrowedDuringCallback = null;
        $lease = new Lease(
            $pool,
            $object,
            function (object $released) use ($pool, &$callbackObject, &$borrowedDuringCallback): void {
                $callbackObject = $released;
                $borrowedDuringCallback = $pool->getBorrowedCount();
            },
        );

        $lease->release();

        $this->assertSame($object, $callbackObject);
        $this->assertSame(1, $borrowedDuringCallback);
        $this->assertSame(0, $pool->getBorrowedCount());
    }

    public function testThrowingReleaseCallbackDiscardsTheObjectAndPropagates(): void
    {
        $destroyed = [];
        $pool = $this->pool(function (object $object) use (&$destroyed): void {
            $destroyed[] = $object;
        });
        $object = $pool->borrow();
        $expected = new RuntimeException('reset failed');
        $lease = new Lease($pool, $object, function () use ($expected): never {
            throw $expected;
        });

        try {
            $lease->release();
            $this->fail('Expected the reset failure to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($expected, $exception);
        }

        $this->assertSame([$object], $destroyed);
        $this->assertSame(0, $pool->getManagedCount());
        $this->assertSame(0, $pool->getBorrowedCount());
    }

    public function testDiscardFailureDoesNotMaskAReleaseCallbackFailure(): void
    {
        $container = $this->container();
        $callbackFailure = new RuntimeException('reset failed');
        $discardFailure = new RuntimeException('discard failed');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($discardFailure));
        $container->instance(ExceptionHandler::class, $handler);

        $pool = new ContractOnlyObjectPool;
        $pool->discardException = $discardFailure;
        $object = new stdClass;
        $lease = new Lease($pool, $object, function () use ($callbackFailure): never {
            throw $callbackFailure;
        });

        try {
            $lease->release();
            $this->fail('Expected the reset failure to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($callbackFailure, $exception);
        }

        $this->assertSame([$object], $pool->discarded);

        unset($lease);
        gc_collect_cycles();

        $this->assertSame([$object], $pool->discarded);
    }

    #[DataProvider('releaseCallbackCancellationProvider')]
    public function testReleaseCallbackPreservesCancellationPrecedence(
        bool $callbackIsCancellation,
        bool $expectCallbackFailure,
        bool $callbackCleanupThrows = false,
        bool $discardCleanupThrows = false,
    ): void {
        $callbackFailure = $callbackIsCancellation
            ? new CanceledException('reset canceled')
            : new RuntimeException('reset failed');
        $discardCancellation = new CanceledException('discard canceled');
        if ($callbackCleanupThrows) {
            $callbackFailure = new RuntimeException('reset cleanup failed', previous: $callbackFailure);
        }
        if ($discardCleanupThrows) {
            $discardCancellation = new RuntimeException('discard cleanup failed', previous: $discardCancellation);
        }
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($discardCancellation))
            ->times($expectCallbackFailure && $discardCleanupThrows ? 1 : 0);
        $this->container()->instance(ExceptionHandler::class, $handler);

        $pool = new ContractOnlyObjectPool;
        $pool->discardException = $discardCancellation;
        $lease = new Lease($pool, new stdClass, function () use ($callbackFailure): never {
            throw $callbackFailure;
        });

        try {
            $lease->release();
            $this->fail('Expected lease release to fail.');
        } catch (Throwable $exception) {
            $this->assertSame(
                $expectCallbackFailure ? $callbackFailure : $discardCancellation,
                $exception,
            );
        }
    }

    public static function releaseCallbackCancellationProvider(): array
    {
        return [
            'ordinary callback failure' => [false, false],
            'canceled callback' => [true, true],
            'chained callback cancellation' => [true, true, true],
            'chained discard cancellation' => [false, false, false, true],
            'both cancellations chained' => [true, true, true, true],
        ];
    }

    public function testDiscardDestroysExactlyOnce(): void
    {
        $destroyed = [];
        $pool = $this->pool(function (object $object) use (&$destroyed): void {
            $destroyed[] = $object;
        });
        $object = $pool->borrow();
        $lease = new Lease($pool, $object);

        $lease->discard();
        $lease->discard();
        $lease->release();

        $this->assertSame([$object], $destroyed);
        $this->assertSame(0, $pool->getManagedCount());
    }

    public function testDestructorReleasesAnAbandonedBorrow(): void
    {
        $pool = $this->pool();
        $object = $pool->borrow();
        $lease = new Lease($pool, $object);

        unset($lease);
        gc_collect_cycles();

        $this->assertSame(0, $pool->getBorrowedCount());
        $this->assertSame(1, $pool->getIdleCount());
        $borrowed = $pool->borrow();
        $this->assertSame($object, $borrowed);
        $pool->release($borrowed);
    }

    public function testDestructorReportsAndSwallowsFinalizationFailures(): void
    {
        $container = $this->container();
        $expected = new RuntimeException('reset failed');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($expected));
        $container->instance(ExceptionHandler::class, $handler);

        $pool = $this->pool();
        $lease = new Lease($pool, $pool->borrow(), function () use ($expected): never {
            throw $expected;
        });

        unset($lease);
        gc_collect_cycles();

        $this->assertSame(0, $pool->getManagedCount());
    }

    public function testLeaseAcceptsAContractImplementationThatDoesNotExtendTheBasePool(): void
    {
        $pool = new ContractOnlyObjectPool;
        $released = new stdClass;
        $discarded = new stdClass;

        (new Lease($pool, $released))->release();
        (new Lease($pool, $discarded))->discard();

        $this->assertSame([$released], $pool->released);
        $this->assertSame([$discarded], $pool->discarded);
    }

    #[DataProvider('failureFinalizerProvider')]
    public function testFailureFinalizersPreserveCancellationPrecedence(
        string $method,
        bool $primaryIsCancellation,
        bool $cleanupIsCancellation,
        bool $expectPrimary,
        bool $primaryCleanupThrows = false,
        bool $cleanupThrowsAgain = false,
    ): void {
        $container = $this->container();
        $primary = $primaryIsCancellation
            ? new CanceledException('operation canceled')
            : new RuntimeException('operation failed');
        $cleanup = $cleanupIsCancellation
            ? new CanceledException('cleanup canceled')
            : new RuntimeException('cleanup failed');
        if ($primaryCleanupThrows) {
            $primary = new RuntimeException('operation cleanup failed', previous: $primary);
        }
        if ($cleanupThrowsAgain) {
            $cleanup = new RuntimeException('finalizer cleanup failed', previous: $cleanup);
        }
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($cleanup))
            ->times($expectPrimary && ! $cleanup instanceof CanceledException ? 1 : 0);
        $container->instance(ExceptionHandler::class, $handler);

        $pool = new ContractOnlyObjectPool;
        $property = $method === 'releaseAfterFailure' ? 'releaseException' : 'discardException';
        $pool->{$property} = $cleanup;
        $lease = new Lease($pool, new stdClass);

        try {
            $lease->{$method}($primary);
            $this->fail('Expected the primary or cleanup failure to be rethrown.');
        } catch (Throwable $exception) {
            $this->assertSame($expectPrimary ? $primary : $cleanup, $exception);
        }
    }

    public static function failureFinalizerProvider(): array
    {
        $cases = [];

        foreach (['releaseAfterFailure', 'discardAfterFailure'] as $method) {
            $cases["{$method}: ordinary primary and cleanup"] = [$method, false, false, true];
            $cases["{$method}: canceled primary and ordinary cleanup"] = [$method, true, false, true];
            $cases["{$method}: ordinary primary and canceled cleanup"] = [$method, false, true, false];
            $cases["{$method}: canceled primary and cleanup"] = [$method, true, true, true];
            $cases["{$method}: chained primary and native cleanup cancellation"] = [$method, true, true, true, true];
            $cases["{$method}: ordinary primary and chained cleanup cancellation"] = [$method, false, true, false, false, true];
            $cases["{$method}: both cancellations chained"] = [$method, true, true, true, true, true];
        }

        return $cases;
    }

    /**
     * Create a tracked object pool.
     */
    private function pool(?Closure $destroyCallback = null): CallbackObjectPool
    {
        $pool = new CallbackObjectPool(
            static fn (): object => new stdClass,
            PoolOptions::fromArray([]),
            $destroyCallback,
        );

        $this->pools[] = $pool;

        return $pool;
    }

    private function container(): Container
    {
        $container = new Container;
        Container::setInstance($container);

        return $container;
    }
}

class ContractOnlyObjectPool implements ObjectPoolContract
{
    public array $released = [];

    public array $discarded = [];

    public ?Throwable $releaseException = null;

    public ?Throwable $discardException = null;

    public function borrow(): object
    {
        return new stdClass;
    }

    public function tryBorrow(): ?object
    {
        return $this->borrow();
    }

    public function release(object $object): void
    {
        $this->released[] = $object;

        if ($this->releaseException !== null) {
            throw $this->releaseException;
        }
    }

    public function discard(object $object): void
    {
        $this->discarded[] = $object;

        if ($this->discardException !== null) {
            throw $this->discardException;
        }
    }

    public function sweepExpired(): void
    {
    }

    public function trimIdle(): void
    {
    }

    public function close(): void
    {
    }

    public function isClosed(): bool
    {
        return false;
    }

    public function isIdleExpired(): bool
    {
        return false;
    }

    public function getBorrowedCount(): int
    {
        return 0;
    }

    public function getManagedCount(): int
    {
        return 0;
    }

    public function getIdleCount(): int
    {
        return 0;
    }

    public function getWaitingCount(): int
    {
        return 0;
    }

    public function getOptions(): PoolOptions
    {
        return PoolOptions::fromArray([]);
    }

    public function getStats(): array
    {
        return ['managed' => 0, 'borrowed' => 0, 'idle' => 0, 'waiting' => 0, 'closed' => false];
    }
}
