<?php

declare(strict_types=1);

namespace Hypervel\Tests\Coroutine;

use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\NonCopyableContext;
use Hypervel\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Coroutine\Exceptions\ChildTerminationTimeoutException;
use Hypervel\Coroutine\Exceptions\WaitTimeoutException;
use Hypervel\Coroutine\Waiter;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Support\Sleep;
use Hypervel\Tests\Context\Fixtures\ThrowingReplicableContext;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_filter;
use function array_values;
use function fclose;
use function fwrite;
use function hrtime;
use function Hypervel\Coroutine\wait;
use function rand;
use function str_repeat;
use function stream_socket_pair;
use function uniqid;

class WaiterTest extends TestCase
{
    use VerifiesDoubles;

    protected function setUp(): void
    {
        parent::setUp();

        $container = new Container;
        $container->instance(Waiter::class, new Waiter);
        Container::setInstance($container);
    }

    public function testDefaultCleanupTimeoutIsExposed(): void
    {
        $this->assertSame(10.0, Waiter::DEFAULT_CLEANUP_TIMEOUT_SECONDS);
        $this->assertSame(
            Waiter::DEFAULT_CLEANUP_TIMEOUT_SECONDS,
            (new ReflectionProperty(Waiter::class, 'cleanupTimeout'))->getValue(new Waiter),
        );
    }

    public function testWait(): void
    {
        $id = uniqid();
        $result = wait(function () use ($id) {
            return $id;
        });

        $this->assertSame($id, $result);

        $id = rand(0, 9999);
        $result = wait(function () use ($id) {
            return $id + 1;
        });

        $this->assertSame($id + 1, $result);
    }

    public function testWaitStartsWithFreshContextByDefault(): void
    {
        CoroutineContext::set('key_a', 'value_a');

        $this->assertNull(wait(
            static fn (): mixed => CoroutineContext::get('key_a')
        ));
    }

    public function testWaitCanCopyAllContext(): void
    {
        CoroutineContext::set('key_a', 'value_a');
        CoroutineContext::set('key_b', 'value_b');

        $readContext = static fn (): array => [
            CoroutineContext::get('key_a'),
            CoroutineContext::get('key_b'),
        ];

        $this->assertSame(['value_a', 'value_b'], wait($readContext, copyContext: true));
        $this->assertSame(['value_a', 'value_b'], wait($readContext, copyContext: []));
    }

    public function testWaitCanCopySelectedContextKeys(): void
    {
        CoroutineContext::set('key_a', 'value_a');
        CoroutineContext::set('key_b', 'value_b');

        $result = (new Waiter)->wait(
            static fn (): array => [
                CoroutineContext::get('key_a'),
                CoroutineContext::get('key_b'),
            ],
            copyContext: ['key_a'],
        );

        $this->assertSame(['value_a', null], $result);
    }

    public function testCopiedContextOmitsSelectedNonCopyableValues(): void
    {
        $resource = new class implements NonCopyableContext {
        };

        CoroutineContext::set('resource', $resource);
        CoroutineContext::set('request_id', 'abc');

        $result = wait(
            static fn (): array => [
                CoroutineContext::get('resource'),
                CoroutineContext::get('request_id'),
            ],
            copyContext: ['resource', 'request_id'],
        );

        $this->assertSame([null, 'abc'], $result);
        $this->assertSame($resource, CoroutineContext::get('resource'));
    }

    public function testContextReplicationFailureIsReportedInsteadOfTimingOut(): void
    {
        CoroutineContext::set('throwing', new ThrowingReplicableContext);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Unable to replicate context.');

        (new Waiter(0.01))->wait(
            static fn (): string => 'never',
            copyContext: true,
        );
    }

    public function testWaitNone(): void
    {
        $callback = function () {
        };
        $result = wait($callback);
        $this->assertSame($result, $callback());
        $this->assertSame(null, $result);

        $callback = function () {
            return null;
        };
        $result = wait($callback);
        $this->assertSame($result, $callback());
        $this->assertSame(null, $result);
    }

    public function testWaitFalse(): void
    {
        $result = wait(static function () {
            return false;
        });

        $this->assertFalse($result);
    }

    public function testWaitException(): void
    {
        $message = uniqid();
        $callback = function () use ($message) {
            throw new RuntimeException($message);
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs($message);
        wait($callback);
    }

    #[DataProvider('copyContexts')]
    public function testParentCancellationDuringStartupReportingCancelsThePublishedChild(bool $copyContext): void
    {
        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        Container::getInstance()->instance(ExceptionHandlerContract::class, $handler);
        $waiter = new Waiter;
        $hookFailure = new RuntimeException('The startup hook failed.');
        $reportStarted = new Channel(1);
        $releaseReport = new Channel(1);
        $parentCoroutineId = null;
        $parentCancellation = null;
        $childCoroutineId = null;
        $childBodyRan = false;

        $handler->expects('report')
            ->with(Argument::same($hookFailure))
            ->resolves(static function () use ($reportStarted, $releaseReport, &$childCoroutineId): void {
                $childCoroutineId = EngineCoroutine::id();
                $reportStarted->push(true);
                $releaseReport->pop();
            });

        Coroutine::afterCreated(static function () use ($hookFailure): void {
            throw $hookFailure;
        });

        $canceller = EngineCoroutine::create(static function () use ($reportStarted, &$parentCoroutineId): void {
            $reportStarted->pop();

            if (\is_int($parentCoroutineId)) {
                EngineCoroutine::cancelById($parentCoroutineId, throwException: true);
            }
        });

        $parent = EngineCoroutine::create(function () use (
            $waiter,
            $copyContext,
            &$parentCoroutineId,
            &$parentCancellation,
            &$childBodyRan,
        ): void {
            $parentCoroutineId = EngineCoroutine::id();

            try {
                $waiter->wait(
                    static function () use (&$childBodyRan): void {
                        $childBodyRan = true;
                    },
                    copyContext: $copyContext,
                );
            } catch (CanceledException $exception) {
                $parentCancellation = $exception;
            }
        });

        try {
            $this->assertInstanceOf(CanceledException::class, $parentCancellation);
            $this->assertFalse($childBodyRan);
            $this->assertIsInt($childCoroutineId);
            $this->assertFalse(Coroutine::exists($childCoroutineId));
        } finally {
            $releaseReport->push(true, 0.001);

            if (\is_int($childCoroutineId) && Coroutine::exists($childCoroutineId)) {
                EngineCoroutine::cancelById($childCoroutineId, throwException: true);
                Coroutine::join([$childCoroutineId], 1);
            }
        }

        $this->assertFalse(Coroutine::exists($parent->getId()));
        $this->assertFalse(Coroutine::exists($canceller->getId()));
    }

    public static function copyContexts(): array
    {
        return [
            'fresh context' => [false],
            'copied context' => [true],
        ];
    }

    public function testChildCancellationDuringStartupReportingIsNotReturnedAsAResult(): void
    {
        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        Container::getInstance()->instance(ExceptionHandlerContract::class, $handler);
        $hookFailure = new RuntimeException('The startup hook failed.');
        $reportStarted = new Channel(1);
        $releaseReport = new Channel(1);
        $childCoroutineId = null;
        $childBodyRan = false;

        $handler->expects('report')
            ->with(Argument::same($hookFailure))
            ->resolves(static function () use ($reportStarted, $releaseReport, &$childCoroutineId): void {
                $childCoroutineId = EngineCoroutine::id();
                $reportStarted->push(true);
                $releaseReport->pop();
            });

        Coroutine::afterCreated(static function () use ($hookFailure): void {
            throw $hookFailure;
        });

        $canceller = EngineCoroutine::create(static function () use ($reportStarted, &$childCoroutineId): void {
            $reportStarted->pop();
            EngineCoroutine::cancelById($childCoroutineId, throwException: true);
        });

        try {
            (new Waiter)->wait(static function () use (&$childBodyRan): void {
                $childBodyRan = true;
            });

            $this->fail('A child canceled during startup should not produce a result.');
        } catch (ChildCancellationException $exception) {
            $this->assertInstanceOf(CanceledException::class, $exception->getPrevious());
        } finally {
            $releaseReport->push(true, 0.001);
            Coroutine::join([$canceller->getId()], 1);
        }

        $this->assertFalse($childBodyRan);
        $this->assertFalse(Coroutine::exists($childCoroutineId));
    }

    public function testParentCancellationCancelsTheOwnedChildAndEscapesExactly(): void
    {
        $waiter = new Waiter;
        $childStarted = new Channel(1);
        $childBlocker = new Channel(1);
        $childCoroutineId = null;
        $childExited = false;
        $parentCancellation = null;

        $parent = EngineCoroutine::create(function () use (
            $waiter,
            $childStarted,
            $childBlocker,
            &$childCoroutineId,
            &$childExited,
            &$parentCancellation,
        ): void {
            try {
                $waiter->wait(function () use ($childStarted, $childBlocker, &$childCoroutineId, &$childExited): void {
                    $childCoroutineId = Coroutine::id();
                    $childStarted->push(true);

                    try {
                        $childBlocker->pop();
                    } finally {
                        $childExited = true;
                    }
                });
            } catch (CanceledException $exception) {
                $parentCancellation = $exception;
            }
        });

        $this->assertTrue($childStarted->pop());

        try {
            $this->assertTrue(EngineCoroutine::cancelById($parent->getId(), throwException: true));
            $this->assertInstanceOf(CanceledException::class, $parentCancellation);
            $this->assertTrue($childExited);
            $this->assertIsInt($childCoroutineId);
            $this->assertFalse(Coroutine::exists($childCoroutineId));
        } finally {
            if (\is_int($childCoroutineId) && Coroutine::exists($childCoroutineId)) {
                EngineCoroutine::cancelById($childCoroutineId, throwException: true);
            }
        }
    }

    public function testNonThrowingParentCancellationIsConvertedAndCancelsTheOwnedChild(): void
    {
        $waiter = new Waiter;
        $childStarted = new Channel(1);
        $childBlocker = new Channel(1);
        $childCoroutineId = null;
        $parentCancellation = null;

        $parent = EngineCoroutine::create(function () use (
            $waiter,
            $childStarted,
            $childBlocker,
            &$childCoroutineId,
            &$parentCancellation,
        ): void {
            try {
                $waiter->wait(function () use ($childStarted, $childBlocker, &$childCoroutineId): void {
                    $childCoroutineId = Coroutine::id();
                    $childStarted->push(true);
                    $childBlocker->pop();
                });
            } catch (CanceledException $exception) {
                $parentCancellation = $exception;
            }
        });

        $this->assertTrue($childStarted->pop());

        try {
            $this->assertTrue(EngineCoroutine::cancelById($parent->getId()));
            $this->assertInstanceOf(CanceledException::class, $parentCancellation);
            $this->assertSame('Waiting for child coroutines was canceled.', $parentCancellation->getMessage());
            $this->assertIsInt($childCoroutineId);
            $this->assertFalse(Coroutine::exists($childCoroutineId));
        } finally {
            if (\is_int($childCoroutineId) && Coroutine::exists($childCoroutineId)) {
                EngineCoroutine::cancelById($childCoroutineId, throwException: true);
            }
        }
    }

    public function testStrictParentCancellationPropagatesOnlyAfterTheChildFinishesItsCleanup(): void
    {
        $waiter = new Waiter;
        $childStarted = new Channel(1);
        $childBlocker = new Channel(1);
        $cleanupStarted = new Channel(1);
        $releaseCleanup = new Channel(1);
        $childCoroutineId = null;
        $childExited = false;
        $outcome = new Channel(1);

        $parent = EngineCoroutine::create(function () use (
            $waiter,
            $childStarted,
            $childBlocker,
            $cleanupStarted,
            $releaseCleanup,
            &$childCoroutineId,
            &$childExited,
            $outcome,
        ): void {
            try {
                $waiter->wait(function () use ($childStarted, $childBlocker, $cleanupStarted, $releaseCleanup, &$childCoroutineId, &$childExited): void {
                    $childCoroutineId = Coroutine::id();
                    $childStarted->push(true);

                    try {
                        $childBlocker->pop();
                    } finally {
                        // Cleanup that yields, such as releasing an external resource.
                        $cleanupStarted->push(true);
                        $releaseCleanup->pop();
                        $childExited = true;
                    }
                }, waitForChildTermination: true);
            } catch (CanceledException $exception) {
                $outcome->push([$exception, $childExited, Coroutine::exists($childCoroutineId)]);
            }
        });

        try {
            $this->assertTrue($childStarted->pop(1));
            $this->assertTrue(EngineCoroutine::cancelById($parent->getId(), throwException: true));
            $this->assertTrue($cleanupStarted->pop(1));
            $this->assertFalse($outcome->pop(0.05));
            $releaseCleanup->push(true);
            [$exception, $exitedFirst, $childAlive] = $outcome->pop(1);
        } finally {
            $this->releaseAndJoin([$childBlocker, $releaseCleanup], [$childCoroutineId, $parent->getId()]);
        }

        $this->assertInstanceOf(CanceledException::class, $exception);
        $this->assertNotSame('Waiting for child coroutines was canceled.', $exception->getMessage());
        $this->assertTrue($exitedFirst);
        $this->assertFalse($childAlive);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testIndependentChildCancellationIsWrappedForTheActiveOwner(bool $cleanupThrows): void
    {
        $waiter = new Waiter;
        $childStarted = new Channel(1);
        $childBlocker = new Channel(1);
        $childCoroutineId = null;
        $childCancellation = null;
        $cleanupException = new RuntimeException('Child cleanup failed.');
        $outcome = null;

        $parent = EngineCoroutine::create(function () use (
            $waiter,
            $childStarted,
            $childBlocker,
            $cleanupThrows,
            $cleanupException,
            &$childCoroutineId,
            &$childCancellation,
            &$outcome,
        ): void {
            try {
                $outcome = $waiter->wait(function () use (
                    $childStarted,
                    $childBlocker,
                    $cleanupThrows,
                    $cleanupException,
                    &$childCoroutineId,
                    &$childCancellation,
                ): void {
                    $childCoroutineId = Coroutine::id();
                    $childStarted->push(true);

                    try {
                        $childBlocker->pop();
                    } catch (CanceledException $exception) {
                        $childCancellation = $exception;
                        throw $exception;
                    } finally {
                        if ($cleanupThrows) {
                            Coroutine::sleep(0.001);
                            throw $cleanupException;
                        }
                    }
                });
            } catch (Throwable $exception) {
                $outcome = $exception;
            }
        });

        try {
            $this->assertTrue($childStarted->pop(1));
            $this->assertIsInt($childCoroutineId);
            $this->assertTrue(EngineCoroutine::cancelById($childCoroutineId, throwException: true));
            Coroutine::join([$parent->getId()], 1);
        } finally {
            $childBlocker->close();
            Coroutine::join([$parent->getId()], 1);
        }

        $this->assertInstanceOf(ChildCancellationException::class, $outcome);
        $this->assertSame('A child coroutine managed by Waiter was canceled while its owner remained active.', $outcome->getMessage());
        $this->assertSame($cleanupThrows ? $cleanupException : $childCancellation, $outcome->getPrevious());
        $this->assertFalse(Coroutine::causedByCancellation($outcome));

        if ($cleanupThrows) {
            $this->assertSame($childCancellation, $cleanupException->getPrevious());
        }
    }

    public function testWaitReturnsAfterDeferredWorkCompletes(): void
    {
        $childCoroutineId = null;
        $deferredWorkCompleted = false;

        $result = wait(function () use (&$childCoroutineId, &$deferredWorkCompleted) {
            $childCoroutineId = Coroutine::id();
            Coroutine::defer(function () use (&$deferredWorkCompleted) {
                Coroutine::sleep(0.001);
                $deferredWorkCompleted = true;
            });

            return 'result';
        });

        $this->assertSame('result', $result);
        $this->assertTrue($deferredWorkCompleted);
        $this->assertIsInt($childCoroutineId);
        $this->assertFalse(Coroutine::exists($childCoroutineId));
    }

    public function testWaitRethrowsExceptionAfterDeferredWorkCompletes(): void
    {
        $childCoroutineId = null;
        $deferredWorkCompleted = false;
        $message = uniqid();

        try {
            wait(function () use (&$childCoroutineId, &$deferredWorkCompleted, $message) {
                $childCoroutineId = Coroutine::id();
                Coroutine::defer(function () use (&$deferredWorkCompleted) {
                    Coroutine::sleep(0.001);
                    $deferredWorkCompleted = true;
                });

                throw new RuntimeException($message);
            });

            $this->fail('The waiter should rethrow the child coroutine exception.');
        } catch (RuntimeException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }

        $this->assertTrue($deferredWorkCompleted);
        $this->assertIsInt($childCoroutineId);
        $this->assertFalse(Coroutine::exists($childCoroutineId));
    }

    public function testWaitReturnException(): void
    {
        $message = uniqid();
        $callback = function () use ($message) {
            return new RuntimeException($message);
        };

        $result = wait($callback);
        $this->assertInstanceOf(RuntimeException::class, $result);
        $this->assertSame($message, $result->getMessage());
    }

    #[TestWith([0, 0.05, 0.001], 'during join')]
    #[TestWith([25_000_000, 0.001, 0.02], 'before the first yield')]
    public function testTimeout(int $startupNanoseconds, float $sleep, float $timeout): void
    {
        $childCoroutineId = null;
        $callback = static function () use (&$childCoroutineId, $startupNanoseconds, $sleep): void {
            $childCoroutineId = Coroutine::id();
            $until = hrtime(true) + $startupNanoseconds;
            while (hrtime(true) < $until);

            Coroutine::sleep($sleep);
        };

        try {
            wait($callback, $timeout);
            $this->fail('The waiter should time out.');
        } catch (WaitTimeoutException $exception) {
            $this->assertSame("Wait failed, reason: Timed out for {$timeout} s", $exception->getMessage());
        }

        $this->assertIsInt($childCoroutineId);
        $this->assertFalse(Coroutine::exists($childCoroutineId));
    }

    public function testTimeoutCancellationTerminatesLoopingOperations(): void
    {
        $childCoroutineId = null;
        $waiter = new class extends Waiter {
            protected float $cleanupTimeout = 0.001;
        };

        try {
            $waiter->wait(function () use (&$childCoroutineId): never {
                $childCoroutineId = Coroutine::id();

                while (true) {
                    Sleep::usleep(1_000);
                }
            }, 0.001);
            $this->fail('The waiter should time out.');
        } catch (WaitTimeoutException) {
        }

        try {
            $this->assertIsInt($childCoroutineId);
            $this->assertFalse(Coroutine::exists($childCoroutineId));
        } finally {
            if (\is_int($childCoroutineId) && Coroutine::exists($childCoroutineId)) {
                EngineCoroutine::cancelById($childCoroutineId, throwException: true);
                Coroutine::join([$childCoroutineId]);
            }
        }
    }

    public function testTimeoutCancellationTerminatesPartiallySentStreamWrites(): void
    {
        $childCoroutineId = null;
        [$reader, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $waiter = new class extends Waiter {
            protected float $cleanupTimeout = 0.001;
        };

        try {
            $waiter->wait(function () use (&$childCoroutineId, $writer): void {
                $childCoroutineId = Coroutine::id();
                // Nothing reads the other end, so the write fills the socket buffer and waits.
                @fwrite($writer, str_repeat('x', 8 * 1024 * 1024));
            }, 0.05);
            $this->fail('The waiter should time out.');
        } catch (WaitTimeoutException) {
        }

        try {
            $this->assertIsInt($childCoroutineId);
            $this->assertFalse(Coroutine::exists($childCoroutineId));
        } finally {
            // Closing the reader fails a write that ignored the cancellation.
            fclose($reader);

            if (\is_int($childCoroutineId)) {
                Coroutine::join([$childCoroutineId]);
            }

            fclose($writer);
        }
    }

    public function testTimeoutWaitsForDeferredCleanupWithinTheCleanupBudget(): void
    {
        $childCoroutineId = null;
        $deferredWorkCompleted = false;
        $waiter = new class extends Waiter {
            protected float $cleanupTimeout = 0.05;
        };

        try {
            $waiter->wait(function () use (&$childCoroutineId, &$deferredWorkCompleted): void {
                $childCoroutineId = Coroutine::id();
                Coroutine::defer(function () use (&$deferredWorkCompleted): void {
                    Coroutine::sleep(0.005);
                    $deferredWorkCompleted = true;
                });
                Coroutine::sleep(0.05);
            }, 0.001);
            $this->fail('The waiter should time out.');
        } catch (WaitTimeoutException) {
        }

        $this->assertTrue($deferredWorkCompleted);
        $this->assertIsInt($childCoroutineId);
        $this->assertFalse(Coroutine::exists($childCoroutineId));
    }

    public function testStrictTimeoutThrowsTheBaseExceptionWhenTheChildStopsWithinTheCleanupBudget(): void
    {
        $childCoroutineId = null;
        $waiter = new class extends Waiter {
            protected float $cleanupTimeout = 0.05;
        };

        try {
            $waiter->wait(function () use (&$childCoroutineId): void {
                $childCoroutineId = Coroutine::id();
                Coroutine::sleep(0.05);
            }, 0.001, waitForChildTermination: true);
            $this->fail('The waiter should time out.');
        } catch (WaitTimeoutException $exception) {
        }

        $this->assertSame(WaitTimeoutException::class, $exception::class);
        $this->assertIsInt($childCoroutineId);
        $this->assertFalse(Coroutine::exists($childCoroutineId));
    }

    public function testTimeoutReturnsWhenTheChildOutlivesTheCleanupBudget(): void
    {
        $childCoroutineId = null;
        $childCompleted = false;
        $trailingWorkStarted = new Channel(1);
        $releaseTrailingWork = new Channel(1);
        $waiter = new class extends Waiter {
            protected float $cleanupTimeout = 0.001;
        };

        try {
            $waiter->wait(function () use (&$childCoroutineId, &$childCompleted, $trailingWorkStarted, $releaseTrailingWork): void {
                $childCoroutineId = Coroutine::id();

                try {
                    Coroutine::sleep(0.05);
                } catch (CanceledException) {
                    $trailingWorkStarted->push(true);
                    $releaseTrailingWork->pop();
                    $childCompleted = true;
                }
            }, 0.001);
            $this->fail('The waiter should time out.');
        } catch (WaitTimeoutException) {
        }

        try {
            $this->assertTrue($trailingWorkStarted->pop(0.01));
            $this->assertFalse($childCompleted);
            $this->assertIsInt($childCoroutineId);
            $this->assertTrue(Coroutine::exists($childCoroutineId));
        } finally {
            $releaseTrailingWork->push(true);

            if (\is_int($childCoroutineId)) {
                Coroutine::join([$childCoroutineId]);
            }
        }

        $this->assertTrue($childCompleted);
        $this->assertFalse(Coroutine::exists($childCoroutineId));
    }

    public function testStrictTimeoutWaitsForChildTerminationAfterTheCleanupBudget(): void
    {
        $childCoroutineId = null;
        $trailingWorkStarted = new Channel(1);
        $releaseTrailingWork = new Channel(1);
        $outcome = new Channel(1);
        $waiter = new class extends Waiter {
            protected float $cleanupTimeout = 0.001;
        };

        Container::getInstance()->instance(Waiter::class, $waiter);

        $waitingCoroutineId = Coroutine::create(function () use (
            &$childCoroutineId,
            $outcome,
            $releaseTrailingWork,
            $trailingWorkStarted,
        ): void {
            try {
                wait(function () use (&$childCoroutineId, $releaseTrailingWork, $trailingWorkStarted): void {
                    $childCoroutineId = Coroutine::id();

                    try {
                        Coroutine::sleep(0.05);
                    } catch (CanceledException) {
                        $trailingWorkStarted->push(true);
                        $releaseTrailingWork->pop();
                    }
                }, timeout: 0.002, waitForChildTermination: true);

                $outcome->push('returned');
            } catch (Throwable $exception) {
                $outcome->push($exception);
            }
        });

        try {
            $this->assertTrue($trailingWorkStarted->pop(0.01));
            $this->assertIsInt($childCoroutineId);
            $this->assertTrue(Coroutine::exists($childCoroutineId));
            $this->assertFalse($outcome->pop(0.05));
        } finally {
            $releaseTrailingWork->push(true);
            Coroutine::join([$waitingCoroutineId]);
        }

        $exception = $outcome->pop(0.01);

        $this->assertInstanceOf(ChildTerminationTimeoutException::class, $exception);
        $this->assertSame(
            'Wait failed, reason: Timed out for 0.002 s and child coroutine did not terminate within 0.001 s',
            $exception->getMessage(),
        );
        $this->assertFalse(Coroutine::exists($childCoroutineId));
    }

    #[DataProvider('timeoutCleanupCancellations')]
    public function testStrictParentCancellationDuringTheTimeoutCleanupWaitsForTheChild(?float $pause): void
    {
        $waiter = new Waiter;
        $cleanupStarted = new Channel(1);
        $releaseCleanup = new Channel(1);
        $childCoroutineId = null;
        $childExited = false;
        $outcome = new Channel(1);

        $parent = EngineCoroutine::create(function () use ($waiter, $cleanupStarted, $releaseCleanup, &$childCoroutineId, &$childExited, $outcome): void {
            try {
                $waiter->wait(function () use ($cleanupStarted, $releaseCleanup, &$childCoroutineId, &$childExited): void {
                    $childCoroutineId = Coroutine::id();

                    try {
                        Coroutine::sleep(1);
                    } finally {
                        $cleanupStarted->push(true);
                        $releaseCleanup->pop();
                        $childExited = true;
                    }
                }, timeout: 0.001, waitForChildTermination: true);
            } catch (Throwable $exception) {
                $outcome->push([$exception, $childExited, Coroutine::exists($childCoroutineId)]);
            }
        });

        try {
            // The timeout canceled the child, whose cleanup has started.
            $this->assertTrue($cleanupStarted->pop(1));

            if ($pause !== null) {
                Coroutine::sleep($pause);
            }

            $this->assertTrue(EngineCoroutine::cancelById($parent->getId(), throwException: true));
            $this->assertFalse($outcome->pop(0.05));
            $releaseCleanup->push(true);
            [$exception, $exitedFirst, $childAlive] = $outcome->pop(1);
        } finally {
            $this->releaseAndJoin([$releaseCleanup], [$childCoroutineId, $parent->getId()]);
        }

        $this->assertSame(CanceledException::class, $exception::class);
        $this->assertTrue($exitedFirst);
        $this->assertFalse($childAlive);
    }

    public static function timeoutCleanupCancellations(): array
    {
        return [
            // Canceling the child switched to it, and the parent has not resumed yet.
            'while canceling the child' => [null],
            'while waiting for the cleanup' => [0.01],
        ];
    }

    /**
     * Release the waits a test controls and join the coroutines it started, whatever its assertions found.
     *
     * @param list<Channel> $channels
     * @param list<null|int> $coroutineIds
     */
    private function releaseAndJoin(array $channels, array $coroutineIds): void
    {
        foreach ($channels as $channel) {
            $channel->close();
        }

        // The child's own wait is at most a one-second sleep.
        Coroutine::join(array_values(array_filter($coroutineIds, is_int(...))), 2);
    }
}
