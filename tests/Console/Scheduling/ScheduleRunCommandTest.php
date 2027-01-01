<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console\Scheduling;

use Carbon\CarbonInterface;
use Closure;
use Hypervel\Console\Commands\ScheduleRunCommand;
use Hypervel\Console\Events\ScheduledBackgroundTaskFinished;
use Hypervel\Console\Events\ScheduledTaskCanceled;
use Hypervel\Console\Events\ScheduledTaskFailed;
use Hypervel\Console\Events\ScheduledTaskFinished;
use Hypervel\Console\Events\ScheduledTaskSkipped;
use Hypervel\Console\Events\ScheduledTaskStarting;
use Hypervel\Console\OutputStyle;
use Hypervel\Console\Scheduling\CallbackEvent;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Console\Scheduling\ScheduledTaskSkipReason;
use Hypervel\Console\View\Components\Factory;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Concurrent;
use Hypervel\Coroutine\Coroutine as HypervelCoroutine;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Coroutine\SignalRegistry;
use Hypervel\Engine\Channel;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Facades\Event as EventFacade;
use Hypervel\Support\Sleep;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use Throwable;

use function array_filter;
use function array_pop;
use function array_values;
use function count;
use function dirname;
use function Hypervel\Coroutine\parallel;
use function Hypervel\Support\defer;
use function is_string;
use function microtime;
use function spl_object_id;
use function substr_count;
use function trim;
use function usleep;

class ScheduleRunCommandTest extends TestCase
{
    use VerifiesDoubles;

    protected array $dispatched;

    protected Dispatcher $dispatcher;

    protected ExceptionHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dispatched = [];

        $this->dispatcher = Double::for(Dispatcher::class)->strict();
        $this->dispatcher->allows('hasListeners')
            ->returns(true);
        $this->dispatcher->allows('dispatch')
            ->resolves(function ($event) {
                $this->dispatched[] = $event;
            });

        $this->handler = Double::for(ExceptionHandler::class)->strict();
    }

    public function testForegroundCallbackDispatchesStartingAndFinishedEvents(): void
    {
        $eventMutex = $this->sharedEventMutex();

        $callbackEvent = new CallbackEvent($eventMutex, function () {
            return 0;
        });

        $command = $this->makeCommand();
        $this->invokeRunEvents($command, [$callbackEvent]);

        $this->assertCount(2, $this->dispatched);
        $this->assertInstanceOf(ScheduledTaskStarting::class, $this->dispatched[0]);
        $this->assertInstanceOf(ScheduledTaskFinished::class, $this->dispatched[1]);
        $this->assertSame($callbackEvent, $this->dispatched[0]->task);
        $this->assertSame($callbackEvent, $this->dispatched[1]->task);
        $this->assertIsFloat($this->dispatched[1]->runtime);
    }

    public function testScheduledCommandDefersNestedCommandWorkUntilTheTaskFinishes(): void
    {
        $calls = [];
        $kernel = $this->app->make(Kernel::class);
        $kernel->command('test:deferred-child', function () use (&$calls): void {
            $calls[] = 'child';
            defer(function () use (&$calls): void {
                $calls[] = 'deferred child';
            });
        });
        $kernel->command('test:deferred-parent', function () use (&$calls): void {
            $calls[] = 'parent';
            defer(function () use (&$calls): void {
                $calls[] = 'deferred parent';
                defer(function () use (&$calls): void {
                    $calls[] = 'deferred during cleanup';
                });
            });
            $this->call('test:deferred-child');
            $calls[] = 'parent finished';
        });
        $event = new Event($this->sharedEventMutex(), 'test:deferred-parent');
        $event->after(function () use (&$calls): void {
            $calls[] = 'after';
        });

        $this->invokeRunEvents($this->makeCommand(), [$event]);

        $this->assertSame([
            'parent',
            'child',
            'parent finished',
            'after',
            'deferred parent',
            'deferred child',
            'deferred during cleanup',
        ], $calls);
    }

    public function testScheduledCommandReceivesArrayParametersAsLiteralArguments(): void
    {
        $received = null;
        $this->app->make(Kernel::class)->command('test:literal {values*} {--model=*} {--keep}', function () use (&$received): void {
            $received = [$this->argument('values'), $this->option('model'), $this->option('keep')];
        });

        $event = (new Schedule(CoordinationCache::make()))->command('test:literal', [
            'App\Models\User',
            '--keep',
            '--model' => ['App\Models\User', 'App\Models\Audit'],
            '--',
            '--not-an-option',
        ]);

        $event->run($this->app);

        $this->assertSame([
            ['App\Models\User', '--not-an-option'],
            ['App\Models\User', 'App\Models\Audit'],
            true,
        ], $received);
    }

    #[DataProvider('deferredTaskOutcomes')]
    public function testDeferredCallbacksRespectTheWholeTaskOutcome(string $outcome, array $expected): void
    {
        $calls = [];
        $exception = new RuntimeException('Task failed');
        $event = new CallbackEvent($this->sharedEventMutex(), function () use (&$calls, $outcome, $exception): bool {
            defer(function () use (&$calls): void {
                $calls[] = 'ordinary';
            });
            defer(function () use (&$calls): void {
                $calls[] = 'always';
            })->always();

            if ($outcome === 'throw') {
                throw $exception;
            }

            return $outcome !== 'false';
        });
        if ($outcome === 'after') {
            $event->after(function () use ($exception): void {
                throw $exception;
            });
        }
        if ($outcome !== 'success') {
            $this->handler->expects('report');
        }
        $nextEvent = new CallbackEvent($this->sharedEventMutex(), function () use (&$calls): void {
            defer(function () use (&$calls): void {
                $calls[] = 'next task';
            });
        });

        $this->invokeRunEvents($this->makeCommand(), [$event, $nextEvent]);

        $this->assertSame([...$expected, 'next task'], $calls);
    }

    /**
     * Provide successful and handled task failures.
     */
    public static function deferredTaskOutcomes(): array
    {
        return [
            'success' => ['success', ['ordinary', 'always']],
            'false return' => ['false', ['always']],
            'thrown callback' => ['throw', ['always']],
            'after callback failure' => ['after', ['always']],
        ];
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCanceledCallbackReleasesItsMutexAndPublishesOnlyTheCancellation(bool $cleanupThrows): void
    {
        $calls = [];
        $cancellation = new CanceledException('Task canceled');
        $cleanup = $cleanupThrows ? new RuntimeException('Task cleanup failed.') : null;
        $lock = Double::for(Lock::class)->strict();
        $mutex = new EventMutex(CoordinationCache::withLock($lock));
        $lock->expects('isLocked')->returns(false);
        $lock->expects('acquire')->returns(true);
        $lock->expects('release')->returns(true);
        $event = new CallbackEvent($mutex, function () use (&$calls, $cancellation, $cleanup): void {
            defer(function () use (&$calls): void {
                $calls[] = 'always';
            })->always();

            try {
                throw $cancellation;
            } finally {
                if ($cleanup !== null) {
                    throw $cleanup;
                }
            }
        });
        $event->name('canceled')->withoutOverlapping()->onFailure(function () use (&$calls): void {
            $calls[] = 'failure';
        });
        $this->handler->expects('report')->never();

        try {
            $this->invokeRunEvents($this->makeCommand(), [$event]);
            $this->fail('Expected the owned task to report cancellation.');
        } catch (ChildCancellationException $exception) {
            $this->assertSame($cleanup ?? $cancellation, $exception->getPrevious());
        }

        $this->assertSame([], $calls);
        $this->assertCount(2, $this->dispatched);
        $this->assertInstanceOf(ScheduledTaskStarting::class, $this->dispatched[0]);
        $this->assertInstanceOf(ScheduledTaskCanceled::class, $this->dispatched[1]);
        $this->assertSame($cleanup ?? $cancellation, $this->dispatched[1]->cancellation);
        $this->assertNull($this->dispatched[1]->runtime);
        $this->assertNull($this->dispatched[1]->exception);
    }

    public function testStartingListenerFailureIsPublishedWithoutARuntimeAndRunsOnlyAlwaysCallbacks(): void
    {
        $calls = [];
        $failed = [];
        $observedExitCode = -1;
        $observedSkipped = true;
        $exception = new RuntimeException('Starting listener failed');
        $this->dispatcher = $this->app->make(Dispatcher::class);
        $this->dispatcher->listen(ScheduledTaskStarting::class, function () use (&$calls, $exception): void {
            defer(function () use (&$calls): void {
                $calls[] = 'ordinary';
            });
            defer(function () use (&$calls): void {
                $calls[] = 'always';
            })->always();

            throw $exception;
        });
        $this->dispatcher->listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event) use (&$failed, &$observedExitCode, &$observedSkipped): void {
            $failed[] = $event;
            $observedExitCode = $event->task->exitCode();
            $observedSkipped = $event->task->wasSkippedDueToOverlapping();
        });
        $event = new CallbackEvent($this->sharedEventMutex(), static fn (): bool => true);
        $event->finish($this->app, 1);
        $event->skippedBecauseOverlapping = true;
        $caught = null;

        try {
            $this->invokeRunEvents($this->makeCommand(), [$event]);
        } catch (RuntimeException $throwable) {
            $caught = $throwable;
        }

        $this->assertSame($exception, $caught);
        $this->assertSame(['always'], $calls);
        $this->assertCount(1, $failed);
        $this->assertSame($exception, $failed[0]->exception);
        $this->assertNull($failed[0]->runtime);
        $this->assertNull($observedExitCode);
        $this->assertFalse($observedSkipped);
        $this->assertSame(1, $event->exitCode);
    }

    #[TestWith([false], 'starting listener canceled')]
    #[TestWith([true], 'failure listener canceled')]
    public function testPreRunCancellationIsPublishedWithAnyEarlierFailure(bool $afterFailure): void
    {
        $cancellation = new CanceledException;
        $failure = $afterFailure ? new RuntimeException('Starting listener failed') : null;
        $this->dispatcher = Double::for(Dispatcher::class)->strict();
        $this->dispatcher->allows('hasListeners')->returns(true);
        $this->dispatcher->allows('dispatch')->resolves(function (object $event) use ($cancellation, $failure): void {
            $this->dispatched[] = $event;

            if ($event instanceof ScheduledTaskStarting) {
                throw $failure ?? $cancellation;
            }

            if ($event instanceof ScheduledTaskFailed) {
                throw $cancellation;
            }
        });
        $this->handler->expects('report')->never();

        try {
            $this->invokeRunEvents($this->makeCommand(), [new CallbackEvent($this->sharedEventMutex(), static fn (): bool => true)]);
            $this->fail('Expected the owned task to report cancellation.');
        } catch (ChildCancellationException $exception) {
            $this->assertSame($cancellation, $exception->getPrevious());
        }

        $canceled = array_pop($this->dispatched);
        $this->assertInstanceOf(ScheduledTaskCanceled::class, $canceled);
        $this->assertSame($cancellation, $canceled->cancellation);
        $this->assertNull($canceled->runtime);
        $this->assertSame($failure, $canceled->exception);
        $this->assertInstanceOf(ScheduledTaskStarting::class, $this->dispatched[0]);
        $this->assertCount($afterFailure ? 2 : 1, $this->dispatched);
    }

    public function testCanceledListenerFailureIsReportedWithoutReplacingTheCancellation(): void
    {
        $cancellation = new CanceledException;
        $listenerFailure = new RuntimeException('Canceled listener failed');
        $this->dispatcher = Double::for(Dispatcher::class)->strict();
        $this->dispatcher->allows('hasListeners')->returns(true);
        $this->dispatcher->allows('dispatch')->resolves(function (object $event) use ($cancellation, $listenerFailure): void {
            throw $event instanceof ScheduledTaskStarting ? $cancellation : $listenerFailure;
        });
        $this->app->instance(ExceptionHandler::class, $this->handler);
        $this->handler->expects('report')->with(Argument::same($listenerFailure));

        try {
            $this->invokeRunEvents($this->makeCommand(), [new CallbackEvent($this->sharedEventMutex(), static fn (): bool => true)]);
            $this->fail('Expected the owned task to report cancellation.');
        } catch (ChildCancellationException $exception) {
            $this->assertSame($cancellation, $exception->getPrevious());
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCancellationDuringDeferredWorkStopsTheRemainingCallbacks(bool $cleanupThrows): void
    {
        $calls = [];
        $cancellation = new CanceledException('Deferred work canceled');
        $cleanup = $cleanupThrows ? new RuntimeException('Deferred cleanup failed.') : null;
        $event = new CallbackEvent($this->sharedEventMutex(), function () use (&$calls, $cancellation, $cleanup): void {
            defer(function () use ($cancellation, $cleanup): void {
                try {
                    throw $cancellation;
                } finally {
                    if ($cleanup !== null) {
                        throw $cleanup;
                    }
                }
            });
            defer(function () use (&$calls): void {
                $calls[] = 'always';
            })->always();
        });

        try {
            $this->invokeRunEvents($this->makeCommand(), [$event]);
            $this->fail('Expected cancellation from deferred work.');
        } catch (ChildCancellationException $exception) {
            $this->assertSame($cleanup ?? $cancellation, $exception->getPrevious());
        }

        $this->assertSame([], $calls);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDeferredCancellationSupersedesAnEarlierTaskFailure(bool $cleanupThrows): void
    {
        $cancellation = new CanceledException('Deferred work canceled');
        $cleanup = $cleanupThrows ? new RuntimeException('Deferred cleanup failed.') : null;
        $calls = [];
        $this->dispatcher = $this->app->make(Dispatcher::class);
        $this->dispatcher->listen(ScheduledTaskStarting::class, static function () use (&$calls, $cancellation, $cleanup): never {
            defer(static function () use ($cancellation, $cleanup): never {
                try {
                    throw $cancellation;
                } finally {
                    if ($cleanup !== null) {
                        throw $cleanup;
                    }
                }
            })->always();
            defer(static function () use (&$calls): void {
                $calls[] = 'later callback';
            })->always();

            throw new RuntimeException('Starting listener failed.');
        });
        $event = new CallbackEvent($this->sharedEventMutex(), static fn (): bool => true);

        try {
            $this->invokeRunEvents($this->makeCommand(), [$event]);
            $this->fail('Expected cancellation to supersede the task failure.');
        } catch (ChildCancellationException $exception) {
            $this->assertSame($cleanup ?? $cancellation, $exception->getPrevious());
        }

        $this->assertSame([], $calls);
    }

    public function testBackgroundTaskDrainsItsCallbacksAfterBackgroundFinishedListeners(): void
    {
        $calls = [];
        $this->app->make(Kernel::class)->command('test:background-defer', function () use (&$calls): void {
            $calls[] = 'command';
            defer(function () use (&$calls): void {
                $calls[] = 'deferred command';
            });
        });
        $this->dispatcher = $this->app->make(Dispatcher::class);
        $this->dispatcher->listen(ScheduledBackgroundTaskFinished::class, function () use (&$calls): void {
            $calls[] = 'background finished';
            defer(function () use (&$calls): void {
                $calls[] = 'deferred listener';
            });
        });
        $event = new Event($this->sharedEventMutex(), 'test:background-defer');
        $event->runInBackground();
        $command = $this->makeCommand();
        $concurrent = new Concurrent(1);
        (new ReflectionProperty($command, 'concurrent'))->setValue($command, $concurrent);

        try {
            $this->invokeRunEvents($command, [$event]);
        } finally {
            $this->waitForConcurrent($concurrent);
        }

        $this->assertSame(['command', 'background finished', 'deferred command', 'deferred listener'], $calls);
    }

    #[DataProvider('skippedBackgroundTasks')]
    public function testSkippedBackgroundTaskDoesNotDispatchCompletion(bool $onAnotherServer): void
    {
        $lock = Double::for(Lock::class)->strict();
        $mutex = new EventMutex(CoordinationCache::withLock($lock));
        $event = new Event($mutex, 'test:skipped-background');
        $event->runInBackground();
        $command = $this->makeCommand();
        $output = $this->captureOutput($command);
        if ($onAnotherServer) {
            $event->onOneServer();
            $schedule = Double::for(Schedule::class)->strict();
            $schedule->expects('serverShouldRun')->with(Argument::same($event), Argument::type(CarbonInterface::class))->returns(false);
            (new ReflectionProperty($command, 'schedule'))->setValue($command, $schedule);
        } else {
            $event->withoutOverlapping();
            $lock->expects('isLocked')->returns(false);
            $lock->expects('acquire')->returns(false);
        }
        $concurrent = new Concurrent(1);
        (new ReflectionProperty($command, 'concurrent'))->setValue($command, $concurrent);

        try {
            $this->invokeRunEvents($command, [$event]);
        } finally {
            $this->waitForConcurrent($concurrent);
        }

        $this->assertSame([], array_values(array_filter(
            $this->dispatched,
            static fn (object $event): bool => $event instanceof ScheduledBackgroundTaskFinished,
        )));

        if ($onAnotherServer) {
            $this->assertStringContainsString(
                'Skipping [test:skipped-background] because the command already ran on another server.',
                $output->fetch(),
            );
        }
    }

    /**
     * Provide the two background dispatch skips.
     */
    public static function skippedBackgroundTasks(): array
    {
        return ['overlapping' => [false], 'another server' => [true]];
    }

    public function testFinishedOutputUsesTheSharedRuntimeFormatterWithoutAppendingUnits(): void
    {
        $event = new ScheduleRunExitCodeEvent($this->sharedEventMutex(), 0, 'test:duration');
        $command = $this->makeCommand(command: new ScheduleRunCommandWithFixedRuntime);
        $output = $this->captureOutput($command);

        $this->invokeRunEvent($command, $event);

        $rendered = $output->fetch();

        $this->assertSame(1, substr_count($rendered, '1.50s'));
        $this->assertStringNotContainsString('1.50sms', $rendered);
    }

    public function testForegroundTaskEvaluationsUseFiniteCoroutinesWithSelectedLogContext(): void
    {
        ContextRepository::getInstance()->add('trace_id', 'parent-trace');
        CoroutineContext::set('__test.schedule.unrelated', 'parent-value');

        $parentCoroutineId = Coroutine::getCid();
        $observations = [];
        $deferred = [];
        $events = [];

        foreach (['first', 'second'] as $name) {
            $event = new CallbackEvent($this->sharedEventMutex(), function () use (&$observations, &$deferred, $name): int {
                $observations[$name]['run'] = [Coroutine::getCid(), count($deferred)];

                return 0;
            });
            $event->when(function () use (&$observations, &$deferred, $name): bool {
                $context = CoroutineContext::get(ContextRepository::CONTEXT_KEY);

                $observations[$name]['filter'] = [
                    Coroutine::getCid(),
                    $context instanceof ContextRepository ? $context->get('trace_id') : null,
                    CoroutineContext::get('__test.schedule.unrelated'),
                    count($deferred),
                ];

                HypervelCoroutine::defer(function () use (&$deferred, $name): void {
                    $deferred[] = $name;
                });

                return true;
            });
            $events[] = $event;
        }

        $command = $this->makeCommand();
        $this->invokeRunEvents($command, $events);

        $this->assertNotSame($parentCoroutineId, $observations['first']['filter'][0]);
        $this->assertNotSame($parentCoroutineId, $observations['second']['filter'][0]);
        $this->assertNotSame($observations['first']['filter'][0], $observations['second']['filter'][0]);
        $this->assertSame($observations['first']['filter'][0], $observations['first']['run'][0]);
        $this->assertSame($observations['second']['filter'][0], $observations['second']['run'][0]);
        $this->assertSame('parent-trace', $observations['first']['filter'][1]);
        $this->assertSame('parent-trace', $observations['second']['filter'][1]);
        $this->assertNull($observations['first']['filter'][2]);
        $this->assertNull($observations['second']['filter'][2]);
        $this->assertSame(0, $observations['first']['filter'][3]);
        $this->assertSame(1, $observations['second']['filter'][3]);
        $this->assertSame(0, $observations['first']['run'][1]);
        $this->assertSame(1, $observations['second']['run'][1]);
        $this->assertSame(['first', 'second'], $deferred);
    }

    public function testRunOncePreservesLogContextAcrossItsOuterCoroutine(): void
    {
        ContextRepository::getInstance()->add('trace_id', 'parent-trace');
        $observedTraceId = null;
        $event = new CallbackEvent($this->sharedEventMutex(), function () use (&$observedTraceId): int {
            $context = CoroutineContext::get(ContextRepository::CONTEXT_KEY);
            $observedTraceId = $context instanceof ContextRepository
                ? $context->get('trace_id')
                : null;

            return 0;
        });

        $schedule = Double::for(Schedule::class)->strict();
        $schedule->expects('dueEventsAt')
            ->with(Argument::same($this->app), Argument::type(CarbonInterface::class))
            ->returns(new Collection([$event]));

        $command = $this->makeCommand();
        (new ReflectionProperty($command, 'schedule'))->setValue($command, $schedule);
        $command->setInput(new ArrayInput(['--whisper' => true], $command->getDefinition()));
        (new ReflectionProperty($command, 'startedAt'))->setValue($command, Date::now());
        $this->captureOutput($command);

        (new ReflectionMethod($command, 'runOnce'))->invoke($command);

        $this->assertSame('parent-trace', $observedTraceId);
    }

    public function testTaskLifecycleEventsAreNotDispatchedWithoutListeners(): void
    {
        $this->dispatcher = Double::for(Dispatcher::class)->strict();
        $this->dispatcher->expects('dispatch')->never();

        $eventMutex = $this->sharedEventMutex();

        $callbackEvent = new CallbackEvent($eventMutex, fn (): int => 0);

        $this->dispatcher->expects('hasListeners')
            ->with(ScheduledTaskStarting::class)
            ->returns(false);
        $this->dispatcher->expects('hasListeners')
            ->with(ScheduledTaskFinished::class)
            ->returns(false);

        $command = $this->makeCommand();
        $this->invokeRunEvents($command, [$callbackEvent]);

        $this->assertSame([], $this->dispatched);
    }

    public function testTaskLifecycleEventsRemainVisibleToEventFakes(): void
    {
        EventFacade::fake([
            ScheduledTaskStarting::class,
            ScheduledTaskFinished::class,
        ]);

        $eventMutex = $this->sharedEventMutex();

        $callbackEvent = new CallbackEvent($eventMutex, fn (): int => 0);

        $command = $this->makeCommand();
        (new ReflectionProperty($command, 'dispatcher'))->setValue($command, EventFacade::getFacadeRoot());

        $this->invokeRunEvents($command, [$callbackEvent]);

        EventFacade::assertDispatched(ScheduledTaskStarting::class);
        EventFacade::assertDispatched(ScheduledTaskFinished::class);
    }

    public function testBackgroundTaskDispatchesAllThreeEvents(): void
    {
        $eventMutex = $this->sharedEventMutex();

        // Use a partial mock of Event so run() succeeds without executing a real command
        $event = Double::for(new Event($eventMutex, 'test:background', null, false))->passthru();
        $event->expects('run');
        $event->runInBackground();

        $command = $this->makeCommand();
        $concurrent = new Concurrent(10);
        (new ReflectionProperty($command, 'concurrent'))->setValue($command, $concurrent);

        $this->invokeRunEvents($command, [$event]);

        $this->waitForConcurrent($concurrent);

        $this->assertCount(3, $this->dispatched);
        $this->assertInstanceOf(ScheduledTaskStarting::class, $this->dispatched[0]);
        $this->assertInstanceOf(ScheduledTaskFinished::class, $this->dispatched[1]);
        $this->assertInstanceOf(ScheduledBackgroundTaskFinished::class, $this->dispatched[2]);
        $this->assertSame($event, $this->dispatched[0]->task);
        $this->assertSame($event, $this->dispatched[1]->task);
        $this->assertSame($event, $this->dispatched[2]->task);
    }

    public function testBackgroundTaskStillDispatchesBackgroundFinishedOnFailure(): void
    {
        $eventMutex = $this->sharedEventMutex();

        $exception = new RuntimeException('Task exploded');

        $event = Double::for(new Event($eventMutex, 'test:failing', null, false))->passthru();
        $event->expects('run')->throws($exception);
        $event->runInBackground();

        $this->handler->expects('report')->with(Argument::same($exception));

        $command = $this->makeCommand();
        $concurrent = new Concurrent(10);
        (new ReflectionProperty($command, 'concurrent'))->setValue($command, $concurrent);

        $this->invokeRunEvents($command, [$event]);

        $this->waitForConcurrent($concurrent);

        // On failure: Starting, Failed (not Finished), then BackgroundFinished
        $this->assertCount(3, $this->dispatched);
        $this->assertInstanceOf(ScheduledTaskStarting::class, $this->dispatched[0]);
        $this->assertInstanceOf(ScheduledTaskFailed::class, $this->dispatched[1]);
        $this->assertInstanceOf(ScheduledBackgroundTaskFinished::class, $this->dispatched[2]);
        $this->assertSame($exception, $this->dispatched[1]->exception);
    }

    public function testThrownRunIsRenderedAsFailedWhenTheEventRetainsAZeroExitCode(): void
    {
        $exception = new RuntimeException('Task exploded after an earlier successful run.');
        $event = Double::for(new Event($this->sharedEventMutex(), 'test:stale-exit', null, false))->passthru();
        $event->finish($this->app, 0);
        $event->expects('run')->throws($exception);

        $this->handler->expects('report')->with(Argument::same($exception));

        $command = $this->makeCommand();
        $output = $this->captureOutput($command);

        $this->invokeRunEvent($command, $event);

        $rendered = $output->fetch();

        $this->assertStringContainsString('Failed', $rendered);
        $this->assertStringNotContainsString('Finished', $rendered);
    }

    public function testFinishedListenerFailureIsRenderedAsFailed(): void
    {
        $exception = new RuntimeException('Finished listener failed.');
        $failedEvent = null;
        $dispatcher = $this->app->make(Dispatcher::class);
        $dispatcher->listen(ScheduledTaskFinished::class, fn () => throw $exception);
        $dispatcher->listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event) use (&$failedEvent): void {
            $failedEvent = $event;
        });
        $this->dispatcher = $dispatcher;

        $this->handler->expects('report')->with(Argument::same($exception));

        $event = new ScheduleRunExitCodeEvent($this->sharedEventMutex(), 0, 'test:listener-failure');
        $command = $this->makeCommand();
        $output = $this->captureOutput($command);

        $this->invokeRunEvent($command, $event);

        $rendered = $output->fetch();

        $this->assertInstanceOf(ScheduledTaskFailed::class, $failedEvent);
        $this->assertSame($exception, $failedEvent->exception);
        $this->assertStringContainsString('Failed', $rendered);
        $this->assertStringNotContainsString('Finished', $rendered);
    }

    public function testNonZeroExitDispatchesAndReportsFailure(): void
    {
        $this->handler->expects('report')
            ->with(Argument::satisfies(fn (Throwable $throwable): bool => $throwable instanceof RuntimeException
                && $throwable->getMessage() === 'Scheduled command [test:non-zero] failed with exit code [1].'));

        $event = new ScheduleRunExitCodeEvent($this->sharedEventMutex(), 1, 'test:non-zero');
        $command = $this->makeCommand();
        $output = $this->captureOutput($command);

        $this->invokeRunEvent($command, $event);

        $this->assertCount(3, $this->dispatched);
        $this->assertInstanceOf(ScheduledTaskStarting::class, $this->dispatched[0]);
        $this->assertInstanceOf(ScheduledTaskFinished::class, $this->dispatched[1]);
        $this->assertInstanceOf(ScheduledTaskFailed::class, $this->dispatched[2]);
        $this->assertSame(
            'Scheduled command [test:non-zero] failed with exit code [1].',
            $this->dispatched[2]->exception->getMessage()
        );
        $this->assertStringContainsString('Failed', $output->fetch());
    }

    public function testFailureAfterTheTaskFinishesReportsTheTaskRuntime(): void
    {
        $finishedEvent = null;
        $failedEvent = null;
        $dispatcher = $this->app->make(Dispatcher::class);
        $dispatcher->listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $event) use (&$finishedEvent): void {
            $finishedEvent = $event;

            // A slow listener, such as one sending an alert, is not part of the task's runtime.
            usleep(50_000);
        });
        $dispatcher->listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event) use (&$failedEvent): void {
            $failedEvent = $event;
        });
        $this->dispatcher = $dispatcher;

        $this->handler->expects('report');

        $command = $this->makeCommand();
        $this->captureOutput($command);

        $this->invokeRunEvent($command, new ScheduleRunExitCodeEvent($this->sharedEventMutex(), 1, 'test:slow-listener'));

        $this->assertInstanceOf(ScheduledTaskFinished::class, $finishedEvent);
        $this->assertInstanceOf(ScheduledTaskFailed::class, $failedEvent);
        $this->assertSame($finishedEvent->runtime, $failedEvent->runtime);
    }

    public function testDurationHandlerReportsAFailingCommandOnce(): void
    {
        $this->dispatcher = $this->app->make(Dispatcher::class);
        $this->handler->expects('report');

        $runtimes = [];

        // The fixture finishes instantly, so a negative threshold reports every run.
        (new Schedule(CoordinationCache::make()))->whenTaskRunsLongerThan(-1, function (Event $task, float $runtime) use (&$runtimes): void {
            $runtimes[] = $runtime;
        });

        $command = $this->makeCommand();
        $this->captureOutput($command);

        $this->invokeRunEvent($command, new ScheduleRunExitCodeEvent($this->sharedEventMutex(), 1, 'test:slow-failure'));

        $this->assertCount(1, $runtimes);
    }

    public function testDurationHandlerThatThrowsIsNotCalledAgainForTheFailedEvent(): void
    {
        $exception = new RuntimeException('Alert transport failed.');
        $this->dispatcher = $this->app->make(Dispatcher::class);
        $this->handler->expects('report')->with(Argument::same($exception));

        $schedule = new Schedule(CoordinationCache::make());
        $throwingCalls = 0;
        $laterCalls = 0;

        $schedule->whenTaskRunsLongerThan(-1, function () use (&$throwingCalls, $exception): void {
            ++$throwingCalls;

            throw $exception;
        });

        $schedule->whenTaskRunsLongerThan(-1, function () use (&$laterCalls): void {
            ++$laterCalls;
        });

        $command = $this->makeCommand();
        $this->captureOutput($command);

        $this->invokeRunEvent($command, new ScheduleRunExitCodeEvent($this->sharedEventMutex(), 0, 'test:throwing-handler'));

        $this->assertSame(1, $throwingCalls);

        // The exception stops the Finished dispatch, so the later registration reports the run through ScheduledTaskFailed.
        $this->assertSame(1, $laterCalls);
    }

    public function testBackgroundNonZeroExitDispatchesAndReportsFailureBeforeBackgroundCompletion(): void
    {
        $this->handler->expects('report')
            ->with(Argument::satisfies(fn (Throwable $throwable): bool => $throwable instanceof RuntimeException
                && $throwable->getMessage() === 'Scheduled command [test:background-non-zero] failed with exit code [1].'));

        $event = new ScheduleRunExitCodeEvent($this->sharedEventMutex(), 1, 'test:background-non-zero');
        $event->runInBackground();

        $command = $this->makeCommand();
        $output = $this->captureOutput($command);
        $concurrent = new Concurrent(10);
        (new ReflectionProperty($command, 'concurrent'))->setValue($command, $concurrent);

        $this->invokeRunEvents($command, [$event]);
        $this->waitForConcurrent($concurrent);

        $this->assertCount(4, $this->dispatched);
        $this->assertInstanceOf(ScheduledTaskStarting::class, $this->dispatched[0]);
        $this->assertInstanceOf(ScheduledTaskFinished::class, $this->dispatched[1]);
        $this->assertInstanceOf(ScheduledTaskFailed::class, $this->dispatched[2]);
        $this->assertInstanceOf(ScheduledBackgroundTaskFinished::class, $this->dispatched[3]);
        $this->assertStringContainsString('Failed', $output->fetch());
    }

    public function testOverlapSkipDoesNotReportThePreviousNonZeroExitAgain(): void
    {
        $this->dispatcher = $this->app->make(Dispatcher::class);
        $failedEvents = [];
        $durationCalls = 0;

        $this->dispatcher->listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event) use (&$failedEvents): void {
            $failedEvents[] = $event;
        });
        (new Schedule(CoordinationCache::make()))->whenTaskRunsLongerThan(-1, function () use (&$durationCalls): void {
            ++$durationCalls;
        });

        $lock = Double::for(Lock::class)->strict();
        $mutex = new EventMutex(CoordinationCache::withLock($lock));
        $lock->expects('acquire')->returns(false);

        $event = new ScheduleRunExitCodeEvent($mutex, 1, 'test:overlap-skip');
        $event->finish($this->app, 1);
        $event->withoutOverlapping();

        $this->handler->expects('report')->never();

        $command = $this->makeCommand();
        $output = $this->captureOutput($command);
        $this->invokeRunEvent($command, $event);

        $this->assertSame([], $failedEvents);
        $this->assertSame(0, $durationCalls);
        $this->assertTrue($event->wasSkippedDueToOverlapping());
        $this->assertNull($event->exitCode());
        $this->assertSame(1, $event->exitCode);

        $rendered = $output->fetch();

        $this->assertStringContainsString('Skipped', $rendered);
        $this->assertStringNotContainsString('Finished', $rendered);
        $this->assertStringNotContainsString('Failed', $rendered);
    }

    public function testConcurrentOverlapSkipDoesNotHideTheRunningEventsNonZeroFailure(): void
    {
        $entered = new Channel(1);
        $release = new Channel(1);
        $skipped = new Channel(1);
        $event = new ScheduleRunConcurrentOverlapEvent(
            $this->sharedEventMutex(),
            $entered,
            $release,
            $skipped,
        );
        $event->withoutOverlapping()->everySecond()->runInBackground();

        $this->handler->expects('report')
            ->with(Argument::satisfies(fn (Throwable $throwable): bool => $throwable instanceof RuntimeException
                && $throwable->getMessage() === 'Scheduled command [test:concurrent-overlap] failed with exit code [1].'));

        $command = $this->makeCommand();
        $concurrent = new Concurrent(2);
        $concurrent->fork(fn () => $this->invokeRunEvent($command, $event));

        $enteredRun = $entered->pop(5.0);
        $skippedRun = false;

        try {
            if ($enteredRun === true) {
                $concurrent->fork(fn () => $this->invokeRunEvent($command, $event));

                $skippedRun = $skipped->pop(5.0);
            }
        } finally {
            $release->push(true, 5.0);
            $this->waitForConcurrent($concurrent);
        }

        $this->assertTrue($enteredRun);
        $this->assertTrue($skippedRun);
        $this->assertTrue($event->skippedBecauseOverlapping);

        $failedEvents = array_values(array_filter(
            $this->dispatched,
            static fn (object $event): bool => $event instanceof ScheduledTaskFailed
        ));

        $this->assertCount(1, $failedEvents);
        $this->assertSame($event, $failedEvents[0]->task);
    }

    public function testBackgroundFinishedEventIsNotDispatchedWithoutListeners(): void
    {
        $this->dispatcher = Double::for(Dispatcher::class)->strict();
        $this->dispatcher->expects('dispatch')->never();

        $eventMutex = $this->sharedEventMutex();

        $event = Double::for(new Event($eventMutex, 'test:background', null, false))->passthru();
        $event->expects('run');
        $event->runInBackground();

        $this->dispatcher->expects('hasListeners')
            ->with(ScheduledTaskStarting::class)
            ->returns(false);
        $this->dispatcher->expects('hasListeners')
            ->with(ScheduledTaskFinished::class)
            ->returns(false);
        $this->dispatcher->expects('hasListeners')
            ->with(ScheduledBackgroundTaskFinished::class)
            ->returns(false);

        $command = $this->makeCommand();
        $concurrent = new Concurrent(10);
        (new ReflectionProperty($command, 'concurrent'))->setValue($command, $concurrent);

        $this->invokeRunEvents($command, [$event]);

        $this->waitForConcurrent($concurrent);

        $this->assertSame([], $this->dispatched);
    }

    public function testSkippedNonRepeatableTaskIsOnlyEvaluatedOncePerMinute(): void
    {
        $deferred = [];
        $eventMutex = $this->sharedEventMutex();

        $callbackEvent = new CallbackEvent($eventMutex, function () {
            return 0;
        });
        $callbackEvent->when(function () use (&$deferred): bool {
            defer(function () use (&$deferred): void {
                $deferred[] = 'filter';
            });

            return false;
        });

        $command = $this->makeCommand();
        $startedAt = CarbonImmutable::parse('2026-05-28 12:34:00');

        $this->invokeRunEvents($command, [$callbackEvent], $startedAt);
        $this->invokeRunEvents($command, [$callbackEvent], $startedAt->addSeconds(30));

        $this->assertCount(1, $this->dispatched);
        $this->assertInstanceOf(ScheduledTaskSkipped::class, $this->dispatched[0]);
        $this->assertSame($callbackEvent, $this->dispatched[0]->task);
        $this->assertSame(['filter'], $deferred);
    }

    public function testSkippedTaskEventIsGuardedByRegisteredListeners(): void
    {
        $this->dispatcher = Double::for(Dispatcher::class)->strict();
        $this->dispatcher->expects('dispatch')->never();

        $eventMutex = $this->sharedEventMutex();

        $callbackEvent = new CallbackEvent($eventMutex, function () {
            return 0;
        });
        $callbackEvent->when(false);

        $this->dispatcher->expects('hasListeners')
            ->with(ScheduledTaskSkipped::class)
            ->returns(false);

        $command = $this->makeCommand();
        $this->invokeRunEvents($command, [$callbackEvent]);

        $this->assertSame([], $this->dispatched);
    }

    public function testOverlapSkipsBeforeStartingAndRespectsTheRepeatInterval(): void
    {
        CarbonImmutable::setTestNow('2026-05-28 12:34:00');
        $lock = Double::for(Lock::class)->strict();
        $mutex = new EventMutex(CoordinationCache::withLock($lock));
        $lock->expects('isLocked')->returns(true);
        $event = (new Event($mutex, 'reports:send'))->everyTenSeconds()->withoutOverlapping()->onOneServer();

        $command = $this->makeCommand();
        $this->invokeRunEvents($command, [$event]);
        $this->invokeRunEvents($command, [$event]);

        $this->assertCount(1, $this->dispatched);
        $this->assertInstanceOf(ScheduledTaskSkipped::class, $this->dispatched[0]);
        $this->assertSame(ScheduledTaskSkipReason::Overlapping, $this->dispatched[0]->reason);
        $this->travel(10)->seconds();
        $this->assertTrue($event->shouldRepeatNow());
    }

    public function testPausedTaskIsSkippedWithoutRunningFilters(): void
    {
        $eventMutex = $this->sharedEventMutex();

        $callbackEvent = Double::for(new CallbackEvent($eventMutex, function () {
            return 0;
        }))->passthru();
        $callbackEvent->expects('filtersPass')->never();

        $cache = Double::for(Cache::class)->strict();
        $cache->expects('get')
            ->with('hypervel:schedule:paused', false)
            ->returns(true);

        $command = $this->makeCommand($cache);
        $this->invokeRunEvents($command, [$callbackEvent]);

        $this->assertCount(1, $this->dispatched);
        $this->assertInstanceOf(ScheduledTaskSkipped::class, $this->dispatched[0]);
        $this->assertSame($callbackEvent, $this->dispatched[0]->task);
        $this->assertSame(ScheduledTaskSkipReason::Paused, $this->dispatched[0]->reason);
    }

    public function testPausedTaskListenerDefersWorkWithinItsOwnCoroutine(): void
    {
        $calls = [];
        $parentCoroutine = Coroutine::getCid();
        $this->dispatcher = $this->app->make(Dispatcher::class);
        $this->dispatcher->listen(ScheduledTaskSkipped::class, function () use (&$calls): void {
            $calls[] = Coroutine::getCid();
            defer(function () use (&$calls): void {
                $calls[] = 'deferred';
            });
        });
        $cache = Double::for(Cache::class)->strict();
        $cache->expects('get')->with('hypervel:schedule:paused', false)->returns(true);
        $event = new CallbackEvent($this->sharedEventMutex(), static fn (): bool => true);

        $this->invokeRunEvents($this->makeCommand($cache), [$event]);

        $this->assertCount(2, $calls);
        $this->assertNotSame($parentCoroutine, $calls[0]);
        $this->assertSame('deferred', $calls[1]);
    }

    public function testTaskMarkedEvenWhenPausedRunsWhileSchedulerIsPaused(): void
    {
        $runCount = 0;

        $eventMutex = $this->sharedEventMutex();

        $callbackEvent = new CallbackEvent($eventMutex, function () use (&$runCount) {
            ++$runCount;

            return 0;
        });
        $callbackEvent->evenWhenPaused();

        $cache = Double::for(Cache::class)->strict();
        $cache->expects('get')
            ->with('hypervel:schedule:paused', false)
            ->returns(true);

        $command = $this->makeCommand($cache);
        $this->invokeRunEvents($command, [$callbackEvent]);

        $this->assertSame(1, $runCount);
        $this->assertCount(2, $this->dispatched);
        $this->assertInstanceOf(ScheduledTaskStarting::class, $this->dispatched[0]);
        $this->assertInstanceOf(ScheduledTaskFinished::class, $this->dispatched[1]);
    }

    public function testPausedNonRepeatableTaskIsOnlyEvaluatedOncePerMinute(): void
    {
        $eventMutex = $this->sharedEventMutex();

        $callbackEvent = new CallbackEvent($eventMutex, function () {
            return 0;
        });

        $cache = Double::for(Cache::class)->strict();
        $cache->expects('get')
            ->with('hypervel:schedule:paused', false)
            ->returns(true);

        $command = $this->makeCommand($cache);
        $startedAt = CarbonImmutable::parse('2026-05-28 12:34:00');

        $this->invokeRunEvents($command, [$callbackEvent], $startedAt);
        $this->invokeRunEvents($command, [$callbackEvent], $startedAt->addSeconds(30));

        $this->assertCount(1, $this->dispatched);
        $this->assertInstanceOf(ScheduledTaskSkipped::class, $this->dispatched[0]);
        $this->assertSame($callbackEvent, $this->dispatched[0]->task);
    }

    public function testPauseAndInterruptChecksDoNotReadTheCacheWhenPollingIsDisabled(): void
    {
        Schedule::withoutInterruptionPolling();

        $runCount = 0;

        $eventMutex = $this->sharedEventMutex();

        $callbackEvent = new CallbackEvent($eventMutex, function () use (&$runCount): int {
            ++$runCount;

            return 0;
        });

        $cache = Double::for(Cache::class)->strict();
        $cache->expects('get')->never();

        $command = $this->makeCommand($cache);
        $this->invokeRunEvents($command, [$callbackEvent]);

        // A stale last check makes shouldInterrupt() read the interrupt signal unless polling is disabled.
        (new ReflectionProperty($command, 'lastChecked'))->setValue($command, CarbonImmutable::now()->subSeconds(5));

        $this->assertSame(1, $runCount);
        $this->assertFalse((new ReflectionMethod($command, 'shouldInterrupt'))->invoke($command));
    }

    public function testNonRepeatableEventOnlyRunsOncePerMinute(): void
    {
        $runCount = 0;

        $eventMutex = $this->sharedEventMutex();

        $callbackEvent = new CallbackEvent($eventMutex, function () use (&$runCount) {
            ++$runCount;
            return 0;
        });

        $command = $this->makeCommand();
        $startedAt = CarbonImmutable::parse('2026-05-28 12:34:00');

        $this->invokeRunEvents($command, [$callbackEvent], $startedAt);
        $this->assertSame(1, $runCount);
        $this->assertNotNull($callbackEvent->lastChecked);

        $this->invokeRunEvents($command, [$callbackEvent], $startedAt->addSeconds(30));
        $this->assertSame(1, $runCount);

        $this->invokeRunEvents($command, [$callbackEvent], $startedAt->addMinute());
        $this->assertSame(2, $runCount);

        // A clock set back into the previous minute neither runs it again nor forgets the later minute's run
        $this->invokeRunEvents($command, [$callbackEvent], $startedAt->addSeconds(59));
        $this->invokeRunEvents($command, [$callbackEvent], $startedAt->addMinute()->addSecond());
        $this->assertSame(2, $runCount);

        // A longer correction keeps scheduling the earlier minutes
        $this->invokeRunEvents($command, [$callbackEvent], $startedAt->subHour());
        $this->assertSame(3, $runCount);

        // Polls without due events count too, so a later correction isn't mistaken for a one-minute one
        $this->invokeRunEvents($command, [], $startedAt->subMinutes(40));
        $this->invokeRunEvents($command, [$callbackEvent], $startedAt->subHour()->subMinute());
        $this->assertSame(4, $runCount);
    }

    public function testRepeatableEventIsThrottledByLastChecked(): void
    {
        Date::setTestNow('2026-05-28 12:34:00');
        $runCount = 0;

        $eventMutex = $this->sharedEventMutex();

        $callbackEvent = new CallbackEvent($eventMutex, function () use (&$runCount) {
            ++$runCount;
            return 0;
        });
        // Make it repeatable (every 10 seconds).
        $callbackEvent->repeatSeconds = 10;

        $command = $this->makeCommand();

        // First call — event runs and sets lastChecked.
        $this->invokeRunEvents($command, [$callbackEvent]);
        $this->assertSame(1, $runCount);

        // Immediately after — shouldRepeatNow() returns false because
        // less than 10 seconds have passed. Event should be skipped.
        $this->invokeRunEvents($command, [$callbackEvent]);
        $this->assertSame(1, $runCount);
    }

    public function testRepeatableEventRestartsItsCycleOnTheFirstCheckOfALaterMinute(): void
    {
        $runs = [];

        $eventMutex = $this->sharedEventMutex();

        $callbackEvent = new CallbackEvent($eventMutex, function () use (&$runs): int {
            $runs[] = Date::now()->format('H:i:s');

            return 0;
        });
        $callbackEvent->repeatSeconds = 5;

        $command = $this->makeCommand();

        // The clock is set back from 12:35:00.1 to 12:34:59.9, which isn't a later minute
        foreach (['12:34:37', '12:34:40', '12:34:42', '12:34:57', '12:35:00.1', '12:34:59.9', '12:35:06'] as $time) {
            Date::setTestNow("2026-05-28 {$time}");
            $this->invokeRunEvents($command, [$callbackEvent]);
        }

        $this->assertSame(['12:34:37', '12:34:42', '12:34:57', '12:35:00', '12:35:06'], $runs);
    }

    #[TestWith([false, false, 'Skipping [test:locked] because the command already ran on another server.'])]
    #[TestWith([true, false, ''])]
    #[TestWith([true, true, 'Skipping [test:locked] because its overlap lock is held.'])]
    public function testLockedEventDoesNotReportAnIdleSchedule(bool $overlap, bool $verbose, string $message): void
    {
        $lock = Double::for(Lock::class)->strict();
        $mutex = new EventMutex(CoordinationCache::withLock($lock));
        $event = (new Event($mutex, 'test:locked'))->onOneServer();

        $schedule = Double::for(Schedule::class)->strict();
        $schedule->expects('dueEventsAt')
            ->with(Argument::same($this->app), Argument::type(CarbonInterface::class))
            ->returns(new Collection([$event]));
        if ($overlap) {
            $event->withoutOverlapping();
            $lock->expects('isLocked')->returns(true);
        } else {
            $schedule->expects('serverShouldRun')
                ->with(Argument::same($event), Argument::type(CarbonInterface::class))
                ->returns(false);
        }

        $command = $this->makeCommand();
        (new ReflectionProperty($command, 'schedule'))->setValue($command, $schedule);
        $command->setInput(new ArrayInput([], $command->getDefinition()));
        (new ReflectionProperty($command, 'startedAt'))->setValue($command, Date::now());
        $output = $this->captureOutput($command);
        if ($verbose) {
            $output->setVerbosity(BufferedOutput::VERBOSITY_VERBOSE);
        }

        (new ReflectionMethod($command, 'runOnce'))->invoke($command);

        $display = $output->fetch();
        if ($message === '') {
            $this->assertSame('', trim($display));
        } else {
            $this->assertStringContainsString($message, $display);
        }
        $this->assertStringNotContainsString('No scheduled commands are ready to run.', $display);
    }

    public function testRepeatEventsPreservesOriginalStartForSingleServerMutex(): void
    {
        Date::setTestNow('2026-05-28 12:34:00');
        Sleep::fake();

        $startedAt = Date::now()->startOfMinute();
        $expectedStartedAt = $startedAt->format('Y-m-d H:i:s');
        $eventMutex = $this->sharedEventMutex();
        $callbackEvent = new CallbackEvent($eventMutex, function () use ($startedAt): int {
            Date::setTestNow($startedAt->copy()->addMinute());

            return 0;
        });
        $callbackEvent->name('single-server-repeat')->onOneServer();
        $callbackEvent->repeatSeconds = 1;
        $callbackEvent->lastChecked = $startedAt->copy()->subSecond();

        $schedule = Double::for(Schedule::class)->strict();
        $schedule->expects('serverShouldRun')
            ->with(
                Argument::same($callbackEvent),
                Argument::satisfies(static fn (CarbonInterface $time): bool => $time->format('Y-m-d H:i:s') === $expectedStartedAt),
            )
            ->returns(true);

        $command = $this->makeCommand();
        (new ReflectionProperty($command, 'schedule'))->setValue($command, $schedule);
        (new ReflectionProperty($command, 'startedAt'))->setValue($command, $startedAt);

        $this->invokeRepeatEvents($command, [$callbackEvent]);

        $this->assertSame($expectedStartedAt, $startedAt->format('Y-m-d H:i:s'));
        Sleep::assertSleptTimes(1);
    }

    public function testRepeatEventsUseTheBackgroundDispatchPath(): void
    {
        Date::setTestNow('2026-05-28 12:34:00');

        $startedAt = Date::now()->startOfMinute();
        $event = Double::for(new Event($this->sharedEventMutex(), 'test:repeating-background', null, false))->passthru();
        $event->expects('run')
            ->resolves(function () use ($startedAt): void {
                Date::setTestNow($startedAt->addMinute());
            });
        $event->repeatSeconds = 1;
        $event->lastChecked = $startedAt->subSecond();
        $event->runInBackground();

        $command = $this->makeCommand();
        $concurrent = new Concurrent(10);
        (new ReflectionProperty($command, 'concurrent'))->setValue($command, $concurrent);
        (new ReflectionProperty($command, 'startedAt'))->setValue($command, $startedAt);

        $this->invokeRepeatEvents($command, [$event]);
        $this->waitForConcurrent($concurrent);

        $backgroundFinished = array_values(array_filter(
            $this->dispatched,
            static fn (object $event): bool => $event instanceof ScheduledBackgroundTaskFinished
        ));

        $this->assertCount(1, $backgroundFinished);
        $this->assertSame($event, $backgroundFinished[0]->task);
    }

    public function testConcurrentFinishesUseRunLocalExitCodeForSuccessAndFailureCallbacks(): void
    {
        $eventMutex = $this->sharedEventMutex();
        $event = new Event($eventMutex, 'test:overlap');
        $channel = new Channel(2);

        $event->then(function () {
            usleep(5000);
        });
        $event->onSuccess(function () use ($channel) {
            $channel->push(CoroutineContext::get('__test.schedule_run') . ':success');
        });
        $event->onFailure(function () use ($channel) {
            $channel->push(CoroutineContext::get('__test.schedule_run') . ':failure');
        });

        parallel([
            function () use ($event) {
                CoroutineContext::set('__test.schedule_run', 'alpha');
                $event->finish($this->app, 0);
            },
            function () use ($event) {
                usleep(2500);
                CoroutineContext::set('__test.schedule_run', 'bravo');
                $event->finish($this->app, 1);
            },
        ]);

        $firstResult = $channel->pop(5.0);
        $secondResult = $channel->pop(5.0);

        if (! is_string($firstResult) || ! is_string($secondResult)) {
            $this->fail('Scheduled completion callbacks did not finish within five seconds.');
        }

        $results = [$firstResult, $secondResult];

        $this->assertContains('alpha:success', $results);
        $this->assertContains('bravo:failure', $results);
    }

    public function testStopSignalMarksTheWorkerToQuit(): void
    {
        $signal = null;
        $this->captureTerminationSignal($signal);
        $command = $this->makeCommand();
        (new ReflectionMethod($command, 'listenForSignals'))->invoke($command);

        $this->assertFalse((new ReflectionProperty($command, 'shouldQuit'))->getValue($command));

        $signal(SIGTERM);

        $this->assertTrue((new ReflectionProperty($command, 'shouldQuit'))->getValue($command));
    }

    public function testInFlightExecutionsFinishBeforeTheWorkerQuits(): void
    {
        Schedule::withoutInterruptionPolling();
        $signal = null;
        $this->captureTerminationSignal($signal);
        $entered = new Channel(1);
        $release = new Channel(1);
        $finished = false;
        $returned = false;
        $mutex = $this->sharedEventMutex();
        $this->app->make(Kernel::class)->command('test:shutdown-drain', function () use ($entered, $release, &$finished): void {
            $entered->push(true, 5.0);
            if ($release->pop(5.0) !== true) {
                throw new RuntimeException('The draining task was not released.');
            }
            $finished = true;
        });
        $event = (new Event($mutex, 'test:shutdown-drain'))->withoutOverlapping()->runInBackground();
        $schedule = Double::for(Schedule::class)->strict();
        $schedule->expects('dueEventsAt')->returns(new Collection([$event]));
        $cache = Double::for(Cache::class)->strict();
        $cache->expects('get')->never();
        $command = $this->makeCommand($cache);
        $command->setInput(new ArrayInput([], $command->getDefinition()));
        $this->captureOutput($command);

        parallel([
            function () use ($command, $schedule, $cache, &$returned): void {
                $command->handle($schedule, $this->dispatcher, CoordinationCache::using($cache), $this->handler);
                $returned = true;
            },
            function () use (&$signal, $entered, $release, $mutex, $event, &$returned): void {
                try {
                    $this->assertTrue($entered->pop(5.0));
                    $signal(SIGTERM);
                    usleep(150000);
                    $this->assertFalse($returned);
                    $this->assertTrue($mutex->exists($event));
                } finally {
                    $release->push(true, 5.0);
                }
            },
        ]);

        $this->assertTrue($returned);
        $this->assertTrue($finished);
        $this->assertFalse($mutex->exists($event));
    }

    #[DataProvider('shutdownAdmissionPhases')]
    public function testNoNewExecutionsAreStartedAfterAStopSignal(string $phase): void
    {
        $signal = null;
        $this->captureTerminationSignal($signal);
        $command = $this->makeCommand();
        (new ReflectionMethod($command, 'listenForSignals'))->invoke($command);
        $calls = [];
        $event = new CallbackEvent($this->sharedEventMutex(), function () use (&$calls, $phase, $signal): void {
            $calls[] = 'first';
            if ($phase === 'foreground task') {
                $signal(SIGTERM);
            }
        });
        $event->name('first')->onOneServer()->when(function () use ($phase, $signal): bool {
            if ($phase === 'filter') {
                $signal(SIGTERM);
            }

            return true;
        });
        $schedule = Double::for(Schedule::class)->strict();
        $schedule->expects('serverShouldRun')->times($phase === 'filter' ? 0 : 1)->resolves(function () use ($phase, $signal): bool {
            if ($phase === 'server claim') {
                $signal(SIGTERM);
            }

            return true;
        });
        (new ReflectionProperty($command, 'schedule'))->setValue($command, $schedule);
        $next = new CallbackEvent($this->sharedEventMutex(), function () use (&$calls): void {
            $calls[] = 'second';
        });
        $next->when(function () use (&$calls): bool {
            $calls[] = 'second filter';

            return true;
        });

        $this->invokeRunEvents($command, [$event, $next]);

        $this->assertSame($phase === 'filter' ? [] : ['first'], $calls);
        $this->assertCount($phase === 'filter' ? 0 : 2, $this->dispatched);
    }

    /**
     * Provide task admission points at which shutdown can arrive.
     */
    public static function shutdownAdmissionPhases(): array
    {
        return [
            'filter' => ['filter'],
            'server claim' => ['server claim'],
            'foreground task' => ['foreground task'],
        ];
    }

    public function testBackgroundTaskWaitingForCapacityDoesNotStartAfterShutdown(): void
    {
        $signal = null;
        $this->captureTerminationSignal($signal);
        $command = $this->makeCommand();
        (new ReflectionMethod($command, 'listenForSignals'))->invoke($command);
        $concurrent = new Concurrent(1);
        (new ReflectionProperty($command, 'concurrent'))->setValue($command, $concurrent);
        $release = new Channel(1);
        $waiting = new Channel(1);
        $this->app->make(Kernel::class)->command('test:occupy-slot', function () use ($release): void {
            if ($release->pop(5.0) !== true) {
                throw new RuntimeException('The running task was not released.');
            }
        });
        $first = (new Event($this->sharedEventMutex(), 'test:occupy-slot'))->runInBackground();
        $second = (new Event($this->sharedEventMutex(), 'test:must-not-run'))->runInBackground()->onOneServer();
        $second->when(function () use ($waiting): bool {
            $waiting->push(true, 5.0);

            return true;
        });
        $schedule = Double::for(Schedule::class)->strict();
        $schedule->expects('serverShouldRun')->never();
        (new ReflectionProperty($command, 'schedule'))->setValue($command, $schedule);

        try {
            parallel([
                function () use ($command, $first, $second): void {
                    $this->invokeRunEvents($command, [$first, $second]);
                },
                function () use ($waiting, $release, $signal): void {
                    try {
                        $this->assertTrue($waiting->pop(5.0));
                        usleep(5000);
                        $signal(SIGTERM);
                    } finally {
                        $release->push(true, 5.0);
                    }
                },
            ]);
        } finally {
            $this->waitForConcurrent($concurrent);
        }

        $this->assertCount(3, $this->dispatched);
        $this->assertSame($first, $this->dispatched[0]->task);
    }

    public function testSecondTerminationSignalReleasesMutexesBeforeTerminating(): void
    {
        $process = new Process([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];

            Swoole\Coroutine\run(function (): void {
                $command = new class extends Hypervel\Console\Commands\ScheduleRunCommand {
                    protected function releaseRunningEventMutexes(): void
                    {
                        echo 'released';
                    }
                };
                (new ReflectionMethod($command, 'listenForSignals'))->invoke($command);
                posix_kill(posix_getpid(), SIGTERM);
                usleep(50000);
                echo 'draining';
                posix_kill(posix_getpid(), SIGTERM);
                usleep(50000);
                exit(1);
            });
            PHP, dirname(__DIR__, 3) . '/vendor/autoload.php']);
        $process->setTimeout(5);

        try {
            $process->run();
            $this->fail('Expected the scheduler to terminate the process with SIGTERM.');
        } catch (ProcessSignaledException) {
            $this->assertSame(SIGTERM, $process->getTermSignal());
            $this->assertSame('drainingreleased', $process->getOutput());
        } finally {
            $process->stop(0);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testSignalCleanupRespectsRunningEventReleaseFlag(bool $releaseOnSignal): void
    {
        $mutex = $this->sharedEventMutex();
        $event = new ScheduleRunExitCodeEvent($mutex, 0, 'test:overlap');
        $event->withoutOverlapping(releaseOnTerminationSignals: $releaseOnSignal);
        $command = $this->makeCommand();
        $heldAfterSignal = null;
        $event->before(static function () use ($command, $mutex, $event, &$heldAfterSignal): void {
            (new ReflectionMethod($command, 'releaseRunningEventMutexes'))->invoke($command);
            $heldAfterSignal = $mutex->exists($event);
        });

        $this->invokeRunEvent($command, $event);

        $this->assertSame(! $releaseOnSignal, $heldAfterSignal);
        $this->assertFalse($mutex->exists($event));
    }

    public function testSignalCleanupPreservesLockHeldByAnotherScheduler(): void
    {
        $mutex = $this->sharedEventMutex();
        $event = (new Event($mutex, 'test:overlap'))->withoutOverlapping();
        $this->assertNotNull($mutex->acquire($event));

        $command = $this->makeCommand();
        (new ReflectionMethod($command, 'registerRunningEvent'))->invoke($command, $event);
        (new ReflectionMethod($command, 'releaseRunningEventMutexes'))->invoke($command);

        $this->assertTrue($mutex->exists($event));
    }

    public function testExpiredBackgroundRunLeavesSuccessorLockedAndRegisteredForSignalCleanup(): void
    {
        $mutex = $this->sharedEventMutex();
        $event = new ScheduleRunExitCodeEvent($mutex, 0, 'test:overlap');
        $event->withoutOverlapping(1)->runInBackground();
        $command = $this->makeCommand();
        $runningEvents = new ReflectionProperty($command, 'runningEvents');
        $entered = new Channel(1);
        $resume = new Channel(1);
        $finished = new Channel(1);
        $event->before(static function () use ($entered, $resume): void {
            $entered->push(true, 5.0);
            $resume->pop(5.0);
        });

        $concurrent = new Concurrent(2);
        $run = function () use ($command, $event, $finished): void {
            $this->invokeRunEvent($command, $event);
            $finished->push(true, 5.0);
        };

        try {
            $concurrent->fork($run);
            $this->assertTrue($entered->pop(5.0));
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(61));
            $concurrent->fork($run);
            $this->assertTrue($entered->pop(5.0));

            $resume->push(true, 5.0);
            $this->assertTrue($finished->pop(5.0));
            $this->assertTrue($mutex->exists($event));
            $this->assertSame(1, $runningEvents->getValue($command)[spl_object_id($event)]['count']);

            (new ReflectionMethod($command, 'releaseRunningEventMutexes'))->invoke($command);
            $this->assertFalse($mutex->exists($event));
        } finally {
            $resume->close();
            $this->waitForConcurrent($concurrent);
        }

        $this->assertSame([], $runningEvents->getValue($command));
    }

    private function sharedEventMutex(): EventMutex
    {
        return new EventMutex(CoordinationCache::make());
    }

    public function testRunningEventIsForgottenWhenEventThrows(): void
    {
        $eventMutex = $this->sharedEventMutex();

        $exception = new RuntimeException('Task exploded');

        $event = Double::for(new Event($eventMutex, 'test:failing', null, false))->passthru();
        $event->expects('run')->throws($exception);

        $this->handler->expects('report')->with(Argument::same($exception));

        $command = $this->makeCommand();
        $this->invokeRunEvent($command, $event);

        $runningEvents = (new ReflectionProperty($command, 'runningEvents'))->getValue($command);

        $this->assertSame([], $runningEvents);
    }

    /**
     * Capture the scheduler's termination callback without sending process signals.
     */
    protected function captureTerminationSignal(?Closure &$callback): void
    {
        $registry = Double::for(SignalRegistry::class)->strict();
        $registry->expects('register')
            ->with(Argument::type(ScheduleRunCommand::class), [SIGTERM, SIGINT, SIGQUIT], Argument::capture($callback));
        $registry->allows('unregister');
        $this->app->instance(SignalRegistry::class, $registry);
    }

    /**
     * Create a ScheduleRunCommand with mocked dependencies.
     */
    protected function makeCommand(
        ?Cache $cache = null,
        ?ScheduleRunCommand $command = null,
    ): ScheduleRunCommand {
        $command ??= new ScheduleRunCommand;
        $command->setHypervel($this->app);
        $command->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput));

        if ($cache === null) {
            $cache = Double::for(Cache::class)->strict();
            $cache->allows('get')
                ->with('hypervel:schedule:paused', false)
                ->returns(false);
        }

        // Set dependencies that are normally injected via handle().
        (new ReflectionProperty($command, 'schedule'))->setValue($command, Double::for(Schedule::class)->strict());
        (new ReflectionProperty($command, 'dispatcher'))->setValue($command, $this->dispatcher);
        (new ReflectionProperty($command, 'cache'))->setValue($command, CoordinationCache::using($cache));
        (new ReflectionProperty($command, 'handler'))->setValue($command, $this->handler);

        return $command;
    }

    /**
     * Capture command output in memory.
     */
    protected function captureOutput(ScheduleRunCommand $command): BufferedOutput
    {
        $output = new BufferedOutput;

        $style = new OutputStyle(new ArrayInput([]), $output);
        $command->setOutput($style);
        (new ReflectionProperty($command, 'components'))->setValue($command, new Factory($style));

        return $output;
    }

    /**
     * Wait for all owned background coroutines to finish.
     */
    protected function waitForConcurrent(Concurrent $concurrent): void
    {
        $deadline = microtime(true) + 5.0;

        while (! $concurrent->isEmpty()) {
            if (microtime(true) >= $deadline) {
                $this->fail('Background scheduled events did not finish within five seconds.');
            }

            Coroutine::sleep(0.001);
        }
    }

    /**
     * Invoke the protected runEvents method.
     */
    protected function invokeRunEvents(ScheduleRunCommand $command, array $events, ?CarbonInterface $startedAt = null): void
    {
        $method = new ReflectionMethod($command, 'runEvents');
        $method->invoke($command, new Collection($events), $startedAt ?? Date::now());
    }

    /**
     * Invoke the protected repeatEvents method.
     */
    protected function invokeRepeatEvents(ScheduleRunCommand $command, array $events): void
    {
        $method = new ReflectionMethod($command, 'repeatEvents');
        $method->invoke($command, new Collection($events));
    }

    /**
     * Invoke the protected runEvent method.
     */
    protected function invokeRunEvent(ScheduleRunCommand $command, Event $event): void
    {
        $method = new ReflectionMethod($command, 'runEvent');
        $method->invoke($command, $event);
    }
}

class ScheduleRunCommandWithFixedRuntime extends ScheduleRunCommand
{
    /**
     * Given a start time, format the total run time for human readability.
     */
    protected function runTimeForHumans(float $startTime, ?float $endTime = null): string
    {
        return '1.50s';
    }
}

class ScheduleRunExitCodeEvent extends Event
{
    public function __construct(EventMutex $mutex, protected int $result, string $command)
    {
        parent::__construct($mutex, $command);
    }

    /**
     * Execute the scheduled event.
     */
    protected function execute(ContainerContract $container): int
    {
        return $this->result;
    }
}

class ScheduleRunConcurrentOverlapEvent extends Event
{
    public function __construct(
        EventMutex $mutex,
        protected Channel $entered,
        protected Channel $release,
        protected Channel $skipped,
    ) {
        parent::__construct($mutex, 'test:concurrent-overlap');
    }

    /**
     * Run the scheduled event.
     */
    public function run(ContainerContract $container): mixed
    {
        $result = parent::run($container);

        if ($this->wasSkippedDueToOverlapping()) {
            if (! $this->skipped->push(true, 5.0)) {
                throw new RuntimeException('Unable to publish the overlap skip signal.');
            }
        }

        return $result;
    }

    /**
     * Execute the scheduled event.
     */
    protected function execute(ContainerContract $container): int
    {
        if (! $this->entered->push(true, 5.0)) {
            throw new RuntimeException('Unable to publish the running event signal.');
        }

        if ($this->release->pop(5.0) !== true) {
            throw new RuntimeException('The running event was not released.');
        }

        return 1;
    }
}
