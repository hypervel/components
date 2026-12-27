<?php

declare(strict_types=1);

namespace Hypervel\Tests\Coroutine;

use Closure;
use Exception;
use Google\Cloud\Core\Exception\ServiceException;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Coroutine\Exceptions\ForeignCancellationException;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Engine\Exceptions\CoroutineDestroyedException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Context\Fixtures\ThrowingReplicableContext;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Swoole\Event;
use Throwable;

use function file_get_contents;
use function hrtime;
use function Hypervel\Coroutine\go;
use function Hypervel\Coroutine\parallel;
use function Hypervel\Coroutine\wait;
use function ini_set;
use function mkdir;
use function usleep;

class CoroutineTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('cancellationExceptions')]
    public function testCancellationClassificationRespectsCoroutineBoundaries(Throwable $exception, bool $expected): void
    {
        $this->assertSame($expected, Coroutine::causedByCancellation($exception));
    }

    /**
     * Distinguish operation cancellation from another coroutine's failure.
     */
    public static function cancellationExceptions(): array
    {
        $cancellation = new CanceledException;
        $cleanup = new RuntimeException('Cleanup failed.', previous: $cancellation);
        $child = new ChildCancellationException('The child stopped.', previous: $cleanup);
        $foreign = new ForeignCancellationException('The shared operation stopped.', previous: $cleanup);
        $dualCause = new ServiceException('Cleanup request failed.', 0, new RuntimeException('Transport failed.'));

        try {
            try {
                throw new CanceledException;
            } finally {
                throw $dualCause;
            }
        } catch (ServiceException) {
            // PHP adds the unwinding cancellation separately from Google's service cause.
        }

        return [
            'direct cancellation' => [$cancellation, true],
            'cleanup replaced cancellation' => [$cleanup, true],
            'nested cleanup' => [new RuntimeException(previous: $cleanup), true],
            'Google service cause' => [new ServiceException('Request failed.', 0, $cancellation), true],
            'Google foreign cause' => [new ServiceException('Request failed.', 0, $foreign), false],
            'Google service cause and PHP cancellation' => [$dualCause, true],
            'independent child' => [$child, false],
            'wrapped independent child' => [new RuntimeException(previous: $child), false],
            'grandchild boundary' => [new ChildCancellationException(previous: $child), false],
            'shared operation' => [$foreign, false],
            'wrapped shared operation' => [new RuntimeException(previous: $foreign), false],
            'ordinary error' => [new RuntimeException, false],
        ];
    }

    #[DataProvider('cancellationPrecedence')]
    public function testFailureSelectionPreservesTheFirstFailureUnlessCancellationTakesPrecedence(
        ?Throwable $kept,
        Throwable $next,
        Throwable $expected,
    ): void {
        $this->assertSame($expected, Coroutine::preferCancellation($kept, $next));
    }

    /**
     * Provide primary and cleanup failures with distinct cancellation ownership.
     */
    public static function cancellationPrecedence(): array
    {
        $ordinary = new RuntimeException('Operation failed.');
        $cleanup = new RuntimeException('Cleanup failed.');
        $cancellation = new CanceledException;
        $wrapped = new RuntimeException('Canceled cleanup failed.', previous: $cancellation);
        $foreign = new ForeignCancellationException(previous: $wrapped);

        return [
            'first failure' => [null, $ordinary, $ordinary],
            'ordinary cleanup' => [$ordinary, $cleanup, $ordinary],
            'direct cleanup cancellation' => [$ordinary, $cancellation, $cancellation],
            'wrapped cleanup cancellation' => [$ordinary, $wrapped, $wrapped],
            'primary cancellation' => [$cancellation, $cleanup, $cancellation],
            'first cancellation wins' => [$wrapped, $cancellation, $wrapped],
            'foreign cleanup is not our cancellation' => [$ordinary, $foreign, $ordinary],
            'own cancellation beats foreign failure' => [$foreign, $wrapped, $wrapped],
        ];
    }

    public function testCreateAndForkReturnPositiveCoroutineIds(): void
    {
        $this->assertGreaterThan(0, Coroutine::create(static fn (): null => null));
        $this->assertGreaterThan(0, Coroutine::fork(static fn (): null => null));
    }

    public function testJoinWaitsForCreatedCoroutines(): void
    {
        $completed = false;
        $coroutineId = Coroutine::create(static function () use (&$completed): void {
            usleep(1000);
            $completed = true;
        });

        $this->assertTrue(Coroutine::join([$coroutineId, $coroutineId], 1));
        $this->assertTrue($completed);
        $this->assertFalse(Coroutine::exists($coroutineId));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testJoinThrowsWhenTheWaitIsCanceled(bool $throw): void
    {
        $release = new Channel(1);
        $child = Coroutine::create(static fn () => $release->pop());
        $parent = Coroutine::id();
        Event::defer(static fn () => EngineCoroutine::cancelById($parent, $throw));

        $this->expectException(CanceledException::class);
        try {
            Coroutine::join([$child], 1);
        } finally {
            $release->close();
        }
    }

    public function testUninterruptibleJoinReportsWhetherAnyChildRemainsActive(): void
    {
        $finished = Coroutine::create(static fn () => null);
        $release = new Channel(1);
        $child = Coroutine::create(static fn () => $release->pop());

        try {
            $this->assertFalse(Coroutine::joinUninterruptibly([$finished, $child], 0.001));
        } finally {
            $release->close();
        }

        $this->assertTrue(Coroutine::joinUninterruptibly([$finished, $child]));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUninterruptibleJoinPropagatesCancellationAfterChildExit(bool $throw): void
    {
        $release = new Channel(1);
        $child = Coroutine::create(static fn () => $release->pop());
        $failure = null;
        $waiter = Coroutine::create(static function () use ($child, &$failure): void {
            try {
                Coroutine::joinUninterruptibly([$child, $child], 0);
            } catch (CanceledException $exception) {
                $failure = $exception;
            }
        });

        try {
            EngineCoroutine::cancelById($waiter, $throw);
            $this->assertTrue(Coroutine::exists($waiter));
        } finally {
            $release->close();
            Coroutine::join([$waiter]);
        }

        $this->assertInstanceOf(CanceledException::class, $failure);
    }

    public function testRepeatedInterruptionsDoNotRestartTheJoinTimeout(): void
    {
        $release = new Channel(1);
        $child = Coroutine::create(static fn () => $release->pop());
        $failure = null;
        $waiter = Coroutine::create(static function () use ($child, &$failure): void {
            try {
                Coroutine::joinUninterruptibly([$child], 0.03);
            } catch (CanceledException $exception) {
                $failure = $exception;
            }
        });

        try {
            $limit = hrtime(true) + 500_000_000;
            while (Coroutine::exists($waiter) && hrtime(true) < $limit) {
                EngineCoroutine::cancelById($waiter);
                Coroutine::sleep(0.002);
            }

            $this->assertInstanceOf(CanceledException::class, $failure);
            $this->assertTrue(Coroutine::exists($child));
        } finally {
            $release->close();
            Coroutine::join([$waiter]);
        }
    }

    public function testJoiningFinishedChildrenAfterAnEarlierWaitWasCanceled(): void
    {
        $parent = Coroutine::id();
        Event::defer(static fn () => EngineCoroutine::cancelById($parent));
        $channel = new Channel(1);
        $channel->pop(1);
        $this->assertTrue($channel->wasCanceled());

        $finished = Coroutine::create(static fn () => null);
        $this->assertTrue(Coroutine::joinUninterruptibly([$finished]));
        $this->assertSame('done', wait(static fn () => 'done'));
        $this->assertSame(['done'], parallel([static fn () => 'done']));
    }

    public function testCoroutineParentId(): void
    {
        $pid = Coroutine::id();
        Coroutine::create(function () use ($pid) {
            $this->assertSame($pid, Coroutine::parentId());
            $pid = Coroutine::id();
            $id = Coroutine::create(function () use ($pid) {
                $this->assertSame($pid, Coroutine::parentId(Coroutine::id()));
                usleep(1000);
            });
            Coroutine::create(function () use ($pid) {
                $this->assertSame($pid, Coroutine::parentId());
            });
            $this->assertSame($pid, Coroutine::parentId($id));
        });
    }

    public function testCoroutineParentIdHasBeenDestroyed(): void
    {
        $id = Coroutine::create(function () {
        });

        try {
            Coroutine::parentId($id);
            $this->assertTrue(false);
        } catch (Throwable $exception) {
            $this->assertInstanceOf(CoroutineDestroyedException::class, $exception);
        }
    }

    public function testCoroutineAndDeferWithException(): void
    {
        $container = new Container;
        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        $container->instance(ExceptionHandlerContract::class, $handler);
        Container::setInstance($container);

        $exception = new Exception;
        $handler->expects('report')->with(Argument::same($exception))->times(2);

        go(static function () use ($exception): never {
            Coroutine::defer(static fn () => throw $exception);

            throw $exception;
        });
    }

    public function testTerminalCancellationIsNotReported(): void
    {
        $container = new Container;
        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        $handler->expects('report')->never();
        $container->instance(ExceptionHandlerContract::class, $handler);
        Container::setInstance($container);
        $blocker = new Channel(1);

        $coroutineId = Coroutine::create(static function () use ($blocker): void {
            $blocker->pop();
        });

        $this->assertTrue(EngineCoroutine::cancelById($coroutineId, throwException: true));
        $this->assertFalse(Coroutine::exists($coroutineId));
    }

    public function testTerminalBoundaryReportsCleanupFailureDuringCancellationOnce(): void
    {
        $container = new Container;
        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        $failure = new RuntimeException('Coroutine cleanup failed.');
        $handler->expects('report')->with(Argument::same($failure));
        $container->instance(ExceptionHandlerContract::class, $handler);
        Container::setInstance($container);
        $blocker = new Channel(1);

        $coroutineId = Coroutine::create(static function () use ($blocker, $failure): void {
            try {
                $blocker->pop();
            } finally {
                throw $failure;
            }
        });

        try {
            $this->assertTrue(EngineCoroutine::cancelById($coroutineId, throwException: true));
            $this->assertFalse(Coroutine::exists($coroutineId));
            $this->assertInstanceOf(CanceledException::class, $failure->getPrevious());
        } finally {
            $blocker->close();
            Coroutine::join([$coroutineId], 1);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTerminalBoundaryContainsCancellationDuringReporting(bool $cleanupFails): void
    {
        $container = new Container;
        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        $container->instance(ExceptionHandlerContract::class, $handler);
        Container::setInstance($container);
        $failure = new RuntimeException('The coroutine failed.');
        $cleanupFailure = new RuntimeException('The reporter cleanup failed.');
        $blocker = new Channel(1);
        $handler->expects('report')->with(Argument::same($failure))
            ->resolves(static function () use ($blocker, $cleanupFails, $cleanupFailure): void {
                try {
                    $blocker->pop();
                } finally {
                    if ($cleanupFails) {
                        throw $cleanupFailure;
                    }
                }
            });

        $coroutineId = Coroutine::create(static fn () => throw $failure);

        try {
            $this->assertTrue(EngineCoroutine::cancelById($coroutineId, throwException: true));
            $this->assertFalse(Coroutine::exists($coroutineId));
            if ($cleanupFails) {
                $this->assertTrue(Coroutine::causedByCancellation($cleanupFailure));
            }
        } finally {
            $blocker->close();
            Coroutine::join([$coroutineId], 1);
        }
    }

    public function testAfterCreatedCallbacksAreExecuted(): void
    {
        $executed = false;

        Coroutine::afterCreated(function () use (&$executed) {
            $executed = true;
        });

        Coroutine::create(function () {
            // The afterCreated callback should have run before this
        });

        $this->assertTrue($executed);
    }

    public function testAfterCreatedCallbacksExecuteInOrder(): void
    {
        $order = [];

        Coroutine::afterCreated(function () use (&$order) {
            $order[] = 1;
        });

        Coroutine::afterCreated(function () use (&$order) {
            $order[] = 2;
        });

        Coroutine::create(function () use (&$order) {
            $order[] = 3;
        });

        $this->assertSame([1, 2, 3], $order);
    }

    public function testForkInstallsCopiedContextBeforeAfterCreatedCallbacks(): void
    {
        CoroutineContext::set('request-id', 'parent-request');
        $observed = [];

        Coroutine::afterCreated(static function () use (&$observed): void {
            $observed['callback'] = CoroutineContext::get('request-id');
        });

        Coroutine::fork(static function () use (&$observed): void {
            $observed['callable'] = CoroutineContext::get('request-id');
        });

        $this->assertSame([
            'callback' => 'parent-request',
            'callable' => 'parent-request',
        ], $observed);
    }

    public function testFlushStateClearsAfterCreatedCallbacks(): void
    {
        $count = 0;

        Coroutine::afterCreated(function () use (&$count) {
            ++$count;
        });

        Coroutine::create(function () {});
        $this->assertSame(1, $count);

        Coroutine::flushState();

        Coroutine::create(function () {});
        $this->assertSame(1, $count); // Should still be 1, callback was flushed
    }

    public function testDetachmentMarkerIsOnlyAvailableDuringChildStartup(): void
    {
        $observed = [];
        Coroutine::afterCreated(static function () use (&$observed): void {
            $observed[] = ['startup', CoroutineContext::has(Coroutine::DETACHED_CONTEXT_KEY)];
        });

        Coroutine::createOwned(
            static function () use (&$observed): void {
                $observed[] = ['callable', CoroutineContext::has(Coroutine::DETACHED_CONTEXT_KEY)];
                Coroutine::fork(static function () use (&$observed): void {
                    $observed[] = ['descendant', CoroutineContext::has(Coroutine::DETACHED_CONTEXT_KEY)];
                });
            },
            static function (Closure $run) use (&$observed): void {
                $run();
                $observed[] = ['wrapper', CoroutineContext::has(Coroutine::DETACHED_CONTEXT_KEY)];
            },
            detached: true,
        );

        $this->assertSame([
            ['startup', true],
            ['callable', false],
            ['startup', false],
            ['descendant', false],
            ['wrapper', false],
        ], $observed);
        $this->assertFalse(CoroutineContext::has(Coroutine::DETACHED_CONTEXT_KEY));
    }

    public function testForksDuringDetachedStartupOnlyDetachWhenRequested(): void
    {
        $observed = [];
        $coroutineIds = [];
        $started = false;
        $wrapper = static function (Closure $run): void {
            $run();
        };

        Coroutine::afterCreated(static function () use (&$observed, &$coroutineIds, &$started, $wrapper): void {
            if ($started) {
                $observed[] = [
                    CoroutineContext::has(Coroutine::DETACHED_CONTEXT_KEY),
                    CoroutineContext::get('request-id'),
                ];

                return;
            }

            $started = true;
            CoroutineContext::set('request-id', 'child-request');
            $callable = static function (): void {};
            $coroutineIds = [
                Coroutine::fork($callable),
                Coroutine::forkOwned($callable, $wrapper),
                Coroutine::forkOwned($callable, $wrapper, detached: true),
            ];

            $observed[] = ['parent', CoroutineContext::has(Coroutine::DETACHED_CONTEXT_KEY)];
        });

        $coroutineId = Coroutine::createOwned(static function (): void {}, $wrapper, detached: true);
        Coroutine::join([...$coroutineIds, $coroutineId]);

        $this->assertSame([
            [false, 'child-request'],
            [false, 'child-request'],
            [true, 'child-request'],
            ['parent', true],
        ], $observed);
        $this->assertFalse(CoroutineContext::has('request-id'));
        $this->assertFalse(CoroutineContext::has(Coroutine::DETACHED_CONTEXT_KEY));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testExceptionReportingCanBeRestored(bool $flushState): void
    {
        try {
            $container = new Container;
            $handler = Double::for(ExceptionHandlerContract::class)->strict();
            $container->instance(ExceptionHandlerContract::class, $handler);
            Container::setInstance($container);

            $handler->expects('report');

            Coroutine::reportExceptions(false);
            Coroutine::create(function () {
                throw new Exception('Reporting is disabled.');
            });

            if ($flushState) {
                Coroutine::flushState();
            } else {
                Coroutine::reportExceptions();
            }

            Coroutine::create(function () {
                throw new Exception('Reporting is enabled again.');
            });
        } finally {
            Coroutine::flushState();
        }
    }

    public function testAfterCreatedCallbackExceptionDoesNotStopOthers(): void
    {
        $container = new Container;
        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        $container->instance(ExceptionHandlerContract::class, $handler);
        Container::setInstance($container);
        $handler->expects('report');

        $secondCallbackRan = false;
        $mainCallableRan = false;

        Coroutine::afterCreated(function () {
            throw new Exception('First callback fails');
        });

        Coroutine::afterCreated(function () use (&$secondCallbackRan) {
            $secondCallbackRan = true;
        });

        Coroutine::create(function () use (&$mainCallableRan) {
            $mainCallableRan = true;
        });

        $this->assertTrue($secondCallbackRan);
        $this->assertTrue($mainCallableRan);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOwnedCoroutineTransfersOwnershipBeforeStartupFailureReportingCanSuspend(bool $cleanupFails): void
    {
        $container = new Container;
        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        $container->instance(ExceptionHandlerContract::class, $handler);
        Container::setInstance($container);
        CoroutineContext::set('request-id', 'child-request');
        $exception = new RuntimeException('The startup hook failed.');
        $cleanupFailure = new RuntimeException('The reporter cleanup failed.');
        $reportStarted = new Channel(1);
        $releaseReport = new Channel(1);
        $reportedContext = null;
        $started = false;
        $finalized = 0;
        $secondCallbackRan = false;
        $mainCallableRan = false;

        $handler->expects('report')
            ->with(Argument::same($exception))
            ->resolves(static function () use ($reportStarted, $releaseReport, &$reportedContext, $cleanupFails, $cleanupFailure): void {
                $reportedContext = CoroutineContext::get('request-id');
                $reportStarted->push(true);
                try {
                    $releaseReport->pop();
                } finally {
                    if ($cleanupFails) {
                        throw $cleanupFailure;
                    }
                }
            });

        if ($cleanupFails) {
            $handler->expects('report')->with(Argument::same($cleanupFailure));
        }

        Coroutine::afterCreated(static function () use ($exception): void {
            throw $exception;
        });
        Coroutine::afterCreated(static function () use (&$secondCallbackRan): void {
            $secondCallbackRan = true;
        });

        $coroutineId = null;

        try {
            $coroutineId = Coroutine::forkOwned(
                static function () use (&$mainCallableRan): void {
                    $mainCallableRan = true;
                },
                static function (Closure $run) use (&$started, &$finalized): void {
                    try {
                        $started = true;
                        $run();
                    } finally {
                        ++$finalized;
                    }
                },
            );

            $this->assertTrue($reportStarted->pop(1));
            $this->assertTrue($started);
            $this->assertSame('child-request', $reportedContext);
            $this->assertFalse($secondCallbackRan);
            $this->assertFalse($mainCallableRan);

            $this->assertTrue(EngineCoroutine::cancelById($coroutineId, throwException: true));
            $this->assertFalse(Coroutine::exists($coroutineId));
            $this->assertSame(1, $finalized);
            $this->assertFalse($secondCallbackRan);
            $this->assertFalse($mainCallableRan);
            if ($cleanupFails) {
                $this->assertTrue(Coroutine::causedByCancellation($cleanupFailure));
            }
        } finally {
            $releaseReport->push(true, 0.001);

            if ($coroutineId !== null && Coroutine::exists($coroutineId)) {
                EngineCoroutine::cancelById($coroutineId, throwException: true);
                Coroutine::join([$coroutineId], 1);
            }
        }
    }

    #[RunInSeparateProcess]
    public function testExceptionHandlerFailureFallsBackToThePhpErrorLog(): void
    {
        $directory = ParallelTesting::tempDir('CoroutineTest');
        (new Filesystem)->deleteDirectory($directory);
        mkdir($directory, 0777, true);
        $errorLog = $directory . '/php-error.log';
        $previousErrorLog = ini_set('error_log', $errorLog);
        $previousLogErrors = ini_set('log_errors', '1');

        try {
            $container = new Container;
            $handler = Double::for(ExceptionHandlerContract::class)->strict();
            $handler->expects('report')
                ->throws(new RuntimeException('The exception reporter failed.'));
            $container->instance(ExceptionHandlerContract::class, $handler);
            Container::setInstance($container);

            Coroutine::create(static function (): void {
                throw new RuntimeException('The coroutine failed.');
            });

            $contents = file_get_contents($errorLog);
            $this->assertIsString($contents);
            $this->assertStringContainsString('The coroutine failed.', $contents);
        } finally {
            if ($previousErrorLog !== false) {
                ini_set('error_log', $previousErrorLog);
            }

            if ($previousLogErrors !== false) {
                ini_set('log_errors', $previousLogErrors);
            }

            (new Filesystem)->deleteDirectory($directory);
        }
    }

    public function testForkSurfacesContextReplicationFailureBeforeCreatingTheChild(): void
    {
        CoroutineContext::set('throwing', new ThrowingReplicableContext);
        $executed = false;

        try {
            Coroutine::fork(static function () use (&$executed): void {
                $executed = true;
            });
            $this->fail('Expected context replication to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to replicate context.', $exception->getMessage());
        }

        $this->assertFalse($executed);
    }
}
