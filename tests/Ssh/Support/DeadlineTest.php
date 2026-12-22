<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Support;

use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Ssh\Exceptions\TimeoutException;
use Hypervel\Ssh\Support\Deadline;
use Hypervel\Support\Sleep;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function hrtime;
use function is_int;

class DeadlineTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert deadline returns operation values.
     */
    public function testDeadlineReturnsOperationValue(): void
    {
        $childCoroutineId = null;
        $deferredWorkCompleted = false;

        $result = (new Deadline)->run(function () use (&$childCoroutineId, &$deferredWorkCompleted): string {
            $childCoroutineId = Coroutine::id();
            Coroutine::defer(function () use (&$deferredWorkCompleted): void {
                Coroutine::sleep(0.001);
                $deferredWorkCompleted = true;
            });

            return 'ok';
        }, 1, 'operation');

        $this->assertSame('ok', $result);
        $this->assertTrue($deferredWorkCompleted);
        $this->assertIsInt($childCoroutineId);
        $this->assertFalse(Coroutine::exists($childCoroutineId));
    }

    public function testFalseOperationResultIsNotCancellation(): void
    {
        $this->assertFalse((new Deadline)->run(static fn (): bool => false, 1, 'health check'));
    }

    public function testStartupCancellationIsReportedInsteadOfTimingOut(): void
    {
        $cancellation = new CanceledException('startup canceled');
        Coroutine::afterCreated(static fn () => throw $cancellation);

        try {
            (new Deadline)->run(static fn () => true, 0.2, 'operation');
            $this->fail('Expected startup to fail.');
        } catch (ChildCancellationException $exception) {
            $this->assertSame($cancellation, $exception->getPrevious());
        }
    }

    public function testExpiredStartupDoesNotLaunchTheOperation(): void
    {
        Coroutine::afterCreated(static function (): void {
            $until = hrtime(true) + 25_000_000;
            while (hrtime(true) < $until);
        });
        $started = false;

        try {
            (new Deadline)->run(static function () use (&$started): void {
                $started = true;
            }, 0.02, 'command');
            $this->fail('Expected the deadline to expire during startup.');
        } catch (TimeoutException) {
            $this->assertFalse($started);
        }
    }

    public function testCanceledCallerPreventsLaunchEvenIfTheStartupReporterConsumesCancellation(): void
    {
        $handler = Double::for(ExceptionHandler::class)->strict();
        Container::getInstance()->instance(ExceptionHandler::class, $handler);
        $handler->expects('report')->resolves(static function (): void {
            try {
                Coroutine::sleep(1);
            } catch (CanceledException) {
                // Simulate a reporter that ignores all delivery failures.
            }
        });
        Coroutine::afterCreated(static fn () => throw new RuntimeException('hook failed'));

        $started = false;
        $failure = null;
        $caller = EngineCoroutine::create(static function () use (&$started, &$failure): void {
            try {
                (new Deadline)->run(static function () use (&$started): void {
                    $started = true;
                }, 5, 'command');
            } catch (Throwable $exception) {
                $failure = $exception;
            }
        });

        EngineCoroutine::cancelById($caller->getId(), throwException: true);
        Coroutine::join([$caller->getId()], 1);

        $this->assertInstanceOf(CanceledException::class, $failure);
        $this->assertFalse($started);
    }

    public function testChildCleanupFailureDoesNotCancelTheCaller(): void
    {
        $failure = new RuntimeException('cleanup failed', previous: new CanceledException);

        try {
            (new Deadline)->run(static fn () => throw $failure, 1, 'health check');
            $this->fail('The child failure must escape.');
        } catch (ChildCancellationException $exception) {
            $this->assertSame($failure, $exception->getPrevious());
            $this->assertFalse(Coroutine::causedByCancellation($exception));
        }
    }

    public function testInlineCancellationEscapesUnchanged(): void
    {
        $cancellation = new CanceledException('health check canceled');

        try {
            (new Deadline)->run(static fn () => throw $cancellation, null, 'health check');
            $this->fail('The operation cancellation must escape.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    /**
     * Assert deadline rethrows operation exceptions.
     */
    public function testDeadlineRethrowsOperationExceptions(): void
    {
        $childCoroutineId = null;
        $deferredWorkCompleted = false;

        try {
            (new Deadline)->run(function () use (&$childCoroutineId, &$deferredWorkCompleted): never {
                $childCoroutineId = Coroutine::id();
                Coroutine::defer(function () use (&$deferredWorkCompleted): void {
                    Coroutine::sleep(0.001);
                    $deferredWorkCompleted = true;
                });

                throw new RuntimeException('failed');
            }, 1, 'operation');
            $this->fail('The deadline should rethrow the operation exception.');
        } catch (RuntimeException $exception) {
            $this->assertSame('failed', $exception->getMessage());
        }

        $this->assertTrue($deferredWorkCompleted);
        $this->assertIsInt($childCoroutineId);
        $this->assertFalse(Coroutine::exists($childCoroutineId));
    }

    /**
     * Assert deadline cancels timed out operations.
     */
    #[TestWith([0, 1], 'during the wait')]
    #[TestWith([25_000_000, 0.001], 'before the first yield')]
    public function testDeadlineCancelsTimedOutOperations(int $startupNanoseconds, float $sleep): void
    {
        $childCoroutineId = null;

        try {
            (new Deadline)->run(static function () use (&$childCoroutineId, $startupNanoseconds, $sleep): bool {
                $childCoroutineId = Coroutine::id();
                $until = hrtime(true) + $startupNanoseconds;
                while (hrtime(true) < $until);

                Coroutine::sleep($sleep);

                return true;
            }, 0.02, 'operation');
            $this->fail('The deadline should time out.');
        } catch (TimeoutException $exception) {
            $this->assertSame('The SSH operation timed out after 0.02 seconds.', $exception->getMessage());
        }

        $this->assertIsInt($childCoroutineId);
        $this->assertFalse(Coroutine::exists($childCoroutineId));
    }

    /**
     * Assert timeout cancellation terminates looping operations.
     */
    public function testDeadlineCancellationTerminatesLoopingOperations(): void
    {
        $childCoroutineId = null;
        $deadline = new class extends Deadline {
            protected float $cleanupTimeout = 0.001;
        };

        try {
            $deadline->run(function () use (&$childCoroutineId): never {
                $childCoroutineId = Coroutine::id();

                while (true) {
                    Sleep::usleep(1_000);
                }
            }, 0.02, 'operation');
            $this->fail('The deadline should time out.');
        } catch (TimeoutException) {
        }

        try {
            $this->assertIsInt($childCoroutineId);
            $this->assertFalse(Coroutine::exists($childCoroutineId));
        } finally {
            if (is_int($childCoroutineId) && Coroutine::exists($childCoroutineId)) {
                EngineCoroutine::cancelById($childCoroutineId, throwException: true);
                Coroutine::join([$childCoroutineId]);
            }
        }
    }

    /**
     * Assert timeout waits for deferred cleanup within its cleanup budget.
     */
    public function testDeadlineWaitsForDeferredCleanupWithinTheCleanupBudget(): void
    {
        $childCoroutineId = null;
        $deferredWorkCompleted = false;
        $deadline = new class extends Deadline {
            protected float $cleanupTimeout = 0.05;
        };

        try {
            $deadline->run(function () use (&$childCoroutineId, &$deferredWorkCompleted): void {
                $childCoroutineId = Coroutine::id();
                Coroutine::defer(function () use (&$deferredWorkCompleted): void {
                    Coroutine::sleep(0.005);
                    $deferredWorkCompleted = true;
                });
                Coroutine::sleep(1);
            }, 0.02, 'operation');
            $this->fail('The deadline should time out.');
        } catch (TimeoutException) {
        }

        $this->assertTrue($deferredWorkCompleted);
        $this->assertIsInt($childCoroutineId);
        $this->assertFalse(Coroutine::exists($childCoroutineId));
    }

    /**
     * Assert timeout returns when the child outlives its cleanup budget.
     */
    public function testDeadlineReturnsWhenTheChildOutlivesTheCleanupBudget(): void
    {
        $childCoroutineId = null;
        $childCompleted = false;
        $trailingWorkStarted = new Channel(1);
        $releaseTrailingWork = new Channel(1);
        $deadline = new class extends Deadline {
            protected float $cleanupTimeout = 0.001;
        };

        try {
            $deadline->run(function () use (&$childCoroutineId, &$childCompleted, $trailingWorkStarted, $releaseTrailingWork): void {
                $childCoroutineId = Coroutine::id();

                try {
                    Coroutine::sleep(1);
                } catch (CanceledException) {
                    $trailingWorkStarted->push(true);
                    $releaseTrailingWork->pop();
                    $childCompleted = true;
                }
            }, 0.02, 'operation');
            $this->fail('The deadline should time out.');
        } catch (TimeoutException) {
        }

        try {
            $this->assertTrue($trailingWorkStarted->pop(0.01));
            $this->assertFalse($childCompleted);
            $this->assertIsInt($childCoroutineId);
            $this->assertTrue(Coroutine::exists($childCoroutineId));
        } finally {
            $releaseTrailingWork->push(true);

            if (is_int($childCoroutineId)) {
                Coroutine::join([$childCoroutineId]);
            }
        }

        $this->assertTrue($childCompleted);
        $this->assertFalse(Coroutine::exists($childCoroutineId));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCallerCancellationDuringTeardownWaitsForTheChild(bool $timesOut): void
    {
        $startedCleanup = new Channel(1);
        $finishCleanup = new Channel(1);
        $cancellation = null;
        $caller = Coroutine::create(static function () use ($startedCleanup, $finishCleanup, $timesOut, &$cancellation): void {
            try {
                (new Deadline)->run(static function () use ($startedCleanup, $finishCleanup, $timesOut): void {
                    Coroutine::defer(static function () use ($startedCleanup, $finishCleanup): void {
                        $startedCleanup->push(true);
                        $finishCleanup->pop(1);
                    });
                    if ($timesOut) {
                        Coroutine::sleep(1);
                    }
                }, $timesOut ? 0.02 : 1, 'operation');
            } catch (CanceledException $exception) {
                $cancellation = $exception;
            }
        });

        try {
            $this->assertTrue($startedCleanup->pop(1));
            // Let canceling the timed-out child finish before interrupting its caller's join.
            Coroutine::sleep(0.001);
            EngineCoroutine::cancelById($caller, true);
            $this->assertTrue(Coroutine::exists($caller));
        } finally {
            $finishCleanup->close();
            Coroutine::join([$caller], 1);
        }

        $this->assertInstanceOf(CanceledException::class, $cancellation);
    }

    #[DataProvider('callerCancellationModes')]
    public function testCallerCancellationReclaimsTheDeadlineChild(bool $throwException, bool $cleanupFails): void
    {
        $childCoroutineId = null;
        $callerFailure = null;
        $operationStarted = new Channel(1);
        $deadline = new class($cleanupFails) extends Deadline {
            /**
             * Create a deadline with optional cleanup failure.
             */
            public function __construct(private bool $cleanupFails)
            {
            }

            /**
             * Complete child cleanup before raising the configured failure.
             */
            protected function cancelAndJoin(int $coroutineId): void
            {
                parent::cancelAndJoin($coroutineId);

                if ($this->cleanupFails) {
                    throw new RuntimeException('secondary cleanup failure');
                }
            }
        };
        $callerCoroutineId = Coroutine::create(function () use ($deadline, &$childCoroutineId, &$callerFailure, $operationStarted): void {
            try {
                $deadline->run(function () use (&$childCoroutineId, $operationStarted): void {
                    $childCoroutineId = Coroutine::id();
                    $operationStarted->push(true);
                    Coroutine::sleep(1);
                }, 1, 'operation');
            } catch (Throwable $exception) {
                $callerFailure = $exception;
            }
        });

        try {
            $this->assertTrue($operationStarted->pop(0.1));
            $this->assertTrue(EngineCoroutine::cancelById($callerCoroutineId, throwException: $throwException));
            Coroutine::join([$callerCoroutineId], 0.1);
            $this->assertInstanceOf(CanceledException::class, $callerFailure);
            $this->assertFalse(Coroutine::exists($callerCoroutineId));
            $this->assertIsInt($childCoroutineId);
            $this->assertFalse(Coroutine::exists($childCoroutineId));
        } finally {
            foreach ([$callerCoroutineId, $childCoroutineId] as $coroutineId) {
                if (is_int($coroutineId) && Coroutine::exists($coroutineId)) {
                    EngineCoroutine::cancelById($coroutineId, throwException: true);
                    Coroutine::join([$coroutineId], 1);
                }
            }
        }
    }

    /**
     * Provide native and throwing cancellation with optional cleanup failure.
     */
    public static function callerCancellationModes(): array
    {
        return [
            'native cancellation' => [false, false],
            'throwing cancellation' => [true, false],
            'native cancellation with cleanup failure' => [false, true],
            'throwing cancellation with cleanup failure' => [true, true],
        ];
    }
}
