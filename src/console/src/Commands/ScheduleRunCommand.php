<?php

declare(strict_types=1);

namespace Hypervel\Console\Commands;

use Carbon\CarbonInterface;
use Closure;
use Hypervel\Console\Command;
use Hypervel\Console\Events\ScheduledBackgroundTaskFinished;
use Hypervel\Console\Events\ScheduledTaskCanceled;
use Hypervel\Console\Events\ScheduledTaskFailed;
use Hypervel\Console\Events\ScheduledTaskFinished;
use Hypervel\Console\Events\ScheduledTaskSkipped;
use Hypervel\Console\Events\ScheduledTaskStarting;
use Hypervel\Console\Scheduling\CallbackEvent;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Console\Scheduling\ScheduledTaskSkipReason;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Concurrent;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Waiter;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Defer\DeferredCallback;
use Hypervel\Support\Defer\DeferredCallbackCollection;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\FailureReporter;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\Sleep;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

use function abs;
use function intdiv;
use function microtime;
use function posix_getpid;
use function round;
use function spl_object_id;
use function sprintf;

#[AsCommand(name: 'schedule:run')]
class ScheduleRunCommand extends Command
{
    use InteractsWithTime;

    /**
     * The handled failure state for the current task coroutine.
     */
    private const string TASK_FAILED_CONTEXT_KEY = '__console.scheduled_task_failed';

    /**
     * The console command signature.
     */
    protected ?string $signature = 'schedule:run
        {--once : Run only once without looping}
        {--concurrency=60 : The number of background tasks to process at once}
        {--whisper : Do not output message indicating that no commands were ready to run}
    ';

    /**
     * The console command description.
     */
    protected string $description = 'Run the scheduled commands';

    /**
     * The schedule instance.
     */
    protected Schedule $schedule;

    /**
     * The event dispatcher.
     */
    protected Dispatcher $dispatcher;

    /**
     * The cache repository implementation.
     */
    protected Cache $cache;

    /**
     * The exception handler.
     */
    protected ExceptionHandler $handler;

    /**
     * The timestamp this scheduler command started running.
     */
    protected ?CarbonInterface $startedAt = null;

    /**
     * Check if any events ran.
     */
    protected bool $eventsRan = false;

    /**
     * Whether this schedule run has been interrupted.
     */
    protected bool $interrupted = false;

    /**
     * Whether a termination signal has requested shutdown.
     */
    protected bool $shouldQuit = false;

    /**
     * Last time the interruption state was checked.
     */
    protected ?CarbonInterface $lastChecked = null;

    /**
     * Check if the scheduler is paused.
     */
    protected bool $paused = false;

    /**
     * Last time the paused state was checked.
     */
    protected ?CarbonInterface $pausedLastChecked = null;

    /**
     * The concurrent instance.
     */
    protected ?Concurrent $concurrent = null;

    /**
     * The minute since the Unix epoch currently represented by the evaluated event cache.
     */
    protected ?int $evaluatedEventsMinute = null;

    /**
     * The non-repeatable events already evaluated for the current minute.
     *
     * @var array<int, true>
     */
    protected array $evaluatedEvents = [];

    /**
     * The events currently running in this process.
     *
     * @var array<int, array{event: Event, count: int<1, max>}>
     */
    protected array $runningEvents = [];

    /**
     * Execute the console command.
     */
    public function handle(
        Schedule $schedule,
        Dispatcher $dispatcher,
        Cache $cache,
        ExceptionHandler $handler,
    ): void {
        $this->startedAt = Date::now();

        $this->schedule = $schedule;
        $this->dispatcher = $dispatcher;
        $this->cache = $cache;
        $this->handler = $handler;

        $this->concurrent = new Concurrent(
            (int) $this->option('concurrency')
        );

        $this->newLine();

        if ($this->option('once') ?: false) {
            $this->runOnce();
            return;
        }

        $this->listenForSignals();

        try {
            $noEventsAlerted = false;
            while (! $this->shouldQuit && ! $this->shouldInterrupt()) {
                $now = Date::now();

                $this->runEvents(
                    $this->schedule->dueEventsAt($this->hypervel, $now),
                    $now
                );

                if (! $this->eventsRan && ! $noEventsAlerted && ! $this->option('whisper')) {
                    $this->components->info('No scheduled commands are ready to run, waiting...');
                    $noEventsAlerted = true;
                }

                Sleep::usleep(100000);
            }

            $this->stop();
        } finally {
            $this->untrap();
        }
    }

    /**
     * Wait for running tasks to finish before stopping the scheduler.
     */
    protected function stop(): void
    {
        $this->components->info('Stopping the scheduling...');

        while (true) {
            if ($this->concurrent->isEmpty()) {
                $this->components->info('Done.');
                break;
            }

            Sleep::usleep(100000);
        }
    }

    /**
     * Run the scheduled events once.
     */
    protected function runOnce(): void
    {
        $events = $this->schedule->dueEventsAt($this->hypervel, $this->startedAt);

        // The finite --once path runs inside Waiter; signal-wait coroutines keep
        // that scheduler coroutine alive, so mutex signal cleanup is long-run only.
        (new Waiter(-1))->wait(function () use ($events) {
            $this->runEvents($events, $this->startedAt);

            if ($events->contains->isRepeatable()) {
                $this->repeatEvents($events->filter->isRepeatable());
            }
        }, copyContext: [ContextRepository::CONTEXT_KEY]);

        if (! $this->eventsRan && ! $this->option('whisper')) {
            $this->components->info('No scheduled commands are ready to run.');
        }
    }

    /**
     * Run the given repeating events for the remainder of the current minute.
     *
     * @param Collection<int, Event> $events
     */
    protected function repeatEvents(Collection $events): void
    {
        $hasEnteredMaintenanceMode = false;
        $endOfMinute = $this->startedAt->copy()->endOfMinute();

        while (Date::now()->lte($endOfMinute)) {
            $paused = $this->isPaused();

            foreach ($events as $event) {
                if ($this->shouldInterrupt()) {
                    return;
                }

                if (! $event->shouldRepeatNow()) {
                    continue;
                }

                if (Date::now()->gt($endOfMinute)) {
                    return;
                }

                $hasEnteredMaintenanceMode = $hasEnteredMaintenanceMode || $this->hypervel->isDownForMaintenance();

                if ($hasEnteredMaintenanceMode && ! $event->runsInMaintenanceMode()) {
                    continue;
                }

                $this->runTaskInCoroutine(function () use ($event, $paused): void {
                    if ($paused && ! $event->runsWhenPaused()) {
                        $event->lastChecked = Date::now();
                        $this->dispatchTaskSkipped($event, ScheduledTaskSkipReason::Paused);

                        return;
                    }

                    if (! $event->filtersPass($this->hypervel)) {
                        $this->dispatchTaskSkipped($event, ScheduledTaskSkipReason::ConditionNotMet);

                        return;
                    }

                    $this->runScheduledEvent($event, $this->startedAt);

                    $this->eventsRan = true;
                });
            }

            Sleep::usleep(100_000);
        }
    }

    /**
     * Evaluate and run the scheduled events for the given time.
     *
     * @param Collection<int, Event> $events
     */
    protected function runEvents(Collection $events, CarbonInterface $startedAt): void
    {
        $paused = $this->isPaused();
        $minute = intdiv($startedAt->getTimestamp(), 60);

        // A clock set back into the previous minute doesn't run its events again, while a longer
        // correction evaluates the earlier minutes again, as a fresh scheduler would. Every poll
        // records its minute, so minutes without due events don't hide a longer correction.
        $isPreviousMinute = $this->evaluatedEventsMinute !== null && $minute === $this->evaluatedEventsMinute - 1;

        if (! $isPreviousMinute && $minute !== $this->evaluatedEventsMinute) {
            $this->evaluatedEventsMinute = $minute;
            $this->evaluatedEvents = [];
        }

        foreach ($events as $event) {
            if ($this->shouldQuit) {
                break;
            }

            // Laravel starts a fresh scheduler each minute, so a repeatable event's first check in a later
            // minute runs regardless of the last check. Otherwise a late check would delay later minutes too.
            if ($event->isRepeatable()
                && $event->lastChecked
                && intdiv($event->lastChecked->getTimestamp(), 60) >= $minute
                && ! $event->shouldRepeatNow()) {
                continue;
            }

            if ($this->hasAlreadyEvaluatedNonRepeatableEvent($event, $isPreviousMinute)) {
                continue;
            }

            $this->runTaskInCoroutine(function () use ($event, $startedAt, $paused): void {
                if ($paused && ! $event->runsWhenPaused()) {
                    $event->lastChecked = Date::now();
                    $this->dispatchTaskSkipped($event, ScheduledTaskSkipReason::Paused);

                    return;
                }

                if (! $event->filtersPass($this->hypervel)) {
                    $this->dispatchTaskSkipped($event, ScheduledTaskSkipReason::ConditionNotMet);

                    return;
                }

                $this->runScheduledEvent($event, $startedAt);

                $this->eventsRan = true;
            });
        }
    }

    /**
     * Run user task evaluation in a finite coroutine.
     */
    protected function runTaskInCoroutine(Closure $callback): void
    {
        (new Waiter(-1))->wait(
            fn () => $this->runTask($callback),
            copyContext: [ContextRepository::CONTEXT_KEY],
        );
    }

    /**
     * Run a task and its deferred callbacks in the owning coroutine.
     *
     * @throws Throwable
     */
    private function runTask(Closure $callback): void
    {
        $exception = null;

        try {
            $callback();
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        // Nested commands leave deferred work to this boundary. Drain after
        // task listeners so callbacks cannot run early.
        if ($exception === null || ! Coroutine::causedByCancellation($exception)) {
            try {
                $this->invokeDeferredCallbacks(
                    $exception === null && ! CoroutineContext::get(self::TASK_FAILED_CONTEXT_KEY, false)
                );
            } catch (Throwable $throwable) {
                if ($exception === null || Coroutine::causedByCancellation($throwable)) {
                    $exception = $throwable;
                }
            }
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Invoke deferred callbacks allowed by the task's outcome.
     */
    private function invokeDeferredCallbacks(bool $successful): void
    {
        $container = Container::getInstance();

        if ($container->resolvedScoped(DeferredCallbackCollection::class)) {
            $container->make(DeferredCallbackCollection::class)
                ->invokeWhen(fn (DeferredCallback $callback): bool => $successful || $callback->always);
        }
    }

    /**
     * Dispatch a scheduled event in the foreground or background.
     */
    protected function runScheduledEvent(Event $event, CarbonInterface $startedAt): void
    {
        $runEvent = function () use ($event, $startedAt): void {
            // Shutdown may be requested while filters run or a background slot is unavailable.
            // Check before the single-server claim: abandoning a successful claim
            // would prevent every server from running this occurrence.
            if ($this->shouldQuit) {
                return;
            }

            $event->onOneServer
                ? $this->runSingleServerEvent($event, $startedAt)
                : $this->runEvent($event);
        };

        if ($event->runInBackground) {
            $this->concurrent->fork(
                fn () => $this->runTask($runEvent),
                [ContextRepository::CONTEXT_KEY],
            );

            return;
        }

        $runEvent();
    }

    /**
     * Determine if the non-repeatable event was already evaluated this minute.
     */
    protected function hasAlreadyEvaluatedNonRepeatableEvent(Event $event, bool $isPreviousMinute): bool
    {
        if ($event->isRepeatable()) {
            return false;
        }

        if ($isPreviousMinute) {
            return true;
        }

        $eventId = spl_object_id($event);

        if (isset($this->evaluatedEvents[$eventId])) {
            return true;
        }

        $this->evaluatedEvents[$eventId] = true;

        return false;
    }

    /**
     * Run the given single server event.
     */
    protected function runSingleServerEvent(Event $event, CarbonInterface $startedAt): void
    {
        if ($this->schedule->serverShouldRun($event, $startedAt)) {
            $this->runEvent($event);
        } else {
            $this->dispatchTaskSkipped($event, ScheduledTaskSkipReason::RanOnAnotherServer);

            $this->components->info(sprintf(
                'Skipping [%s] because the command already ran on another server.',
                $event->getSummaryForDisplay()
            ));
        }
    }

    /**
     * Run the given event.
     */
    protected function runEvent(Event $event): void
    {
        $summary = $event->getSummaryForDisplay();

        $command = $event instanceof CallbackEvent
            ? $summary
            : $event->command;

        $description = sprintf(
            '<fg=gray>%s</> Running [%s]%s',
            CarbonImmutable::now()->format('Y-m-d H:i:s'),
            $command,
            $event->runInBackground ? ' in background (coroutine)' : '',
        );

        $this->eventsRan = true;

        // Tasks can overlap, so write complete lines instead of leaving a task row open.
        $this->line($description);

        $runtime = null;
        $failure = null;
        $running = false;
        $skippedBecauseOverlapping = false;

        // Starting listeners can begin task telemetry, so every exit from here on publishes
        // an outcome: cancellation publishes ScheduledTaskCanceled in place of the one it prevented.
        try {
            if ($this->dispatcher->hasListeners(ScheduledTaskStarting::class)) {
                $event->resetRunState();
                $this->dispatcher->dispatch(new ScheduledTaskStarting($event));
            }

            $start = microtime(true);

            $this->registerRunningEvent($event);
            $running = true;

            try {
                $event->run($this->hypervel);
                $runtime = round(microtime(true) - $start, 2);
                $skippedBecauseOverlapping = $event->wasSkippedDueToOverlapping();

                if ($this->dispatcher->hasListeners(ScheduledTaskFinished::class)) {
                    $this->dispatcher->dispatch(new ScheduledTaskFinished($event, $runtime));
                }

                $this->eventsRan = true;

                $exitCode = $event->exitCode();

                if (
                    ! $skippedBecauseOverlapping
                    && $exitCode !== null
                    && $exitCode !== 0
                ) {
                    throw new RuntimeException(
                        "Scheduled command [{$command}] failed with exit code [{$exitCode}]."
                    );
                }
            } catch (Throwable $e) {
                if (Coroutine::causedByCancellation($e)) {
                    throw $e;
                }

                $failure = $e;
                // runEvent reports ordinary failures instead of throwing them to
                // runTask; keep that outcome local to this task's deferred work.
                CoroutineContext::set(self::TASK_FAILED_CONTEXT_KEY, true);

                if ($this->dispatcher->hasListeners(ScheduledTaskFailed::class)) {
                    // Unlike upstream, a run that fails after the task finished (a failing exit code or a throwing
                    // Finished listener) reports the task's own runtime, without the time its Finished listeners took.
                    $this->dispatcher->dispatch(new ScheduledTaskFailed(
                        $event,
                        $e,
                        $runtime ?? round(microtime(true) - $start, 2)
                    ));
                }

                $this->handler->report($e);
            } finally {
                $this->forgetRunningEvent($event);
            }
        } catch (Throwable $throwable) {
            // A failure before the task ran still aborts the run, as upstream.
            if (! $running && ! Coroutine::causedByCancellation($throwable)) {
                $failure = $throwable;

                try {
                    if ($this->dispatcher->hasListeners(ScheduledTaskFailed::class)) {
                        $this->dispatcher->dispatch(new ScheduledTaskFailed($event, $throwable));
                    }
                } catch (Throwable $listenerFailure) {
                    if (Coroutine::causedByCancellation($listenerFailure)) {
                        $throwable = $listenerFailure;
                    } else {
                        FailureReporter::report($listenerFailure);
                    }
                }
            }

            if (Coroutine::causedByCancellation($throwable)) {
                try {
                    if ($this->dispatcher->hasListeners(ScheduledTaskCanceled::class)) {
                        $this->dispatcher->dispatch(new ScheduledTaskCanceled(
                            $event,
                            $throwable,
                            $runtime,
                            $failure,
                        ));
                    }
                } catch (Throwable $listenerFailure) {
                    // The cancellation keeps precedence; the listener failure is still reported.
                    FailureReporter::report($listenerFailure);
                }
            }

            throw $throwable;
        }

        $status = match (true) {
            $failure !== null => '<error>Failed</error>',
            $skippedBecauseOverlapping => '<comment>Skipped</comment>',
            $event->exitCode() === 0 => '<info>Finished</info>',
            default => '<error>Failed</error>',
        };

        $finishDescription = sprintf(
            '<fg=gray>%s</> %s [%s] <fg=gray>%s</>',
            CarbonImmutable::now()->format('Y-m-d H:i:s'),
            $status,
            $command,
            $this->runTimeForHumans($start),
        );

        $this->line($finishDescription);

        if ($event->runInBackground
            && ! $skippedBecauseOverlapping
            && $this->dispatcher->hasListeners(ScheduledBackgroundTaskFinished::class)
        ) {
            $this->dispatcher->dispatch(new ScheduledBackgroundTaskFinished($event));
        }
    }

    /**
     * Determine if the schedule is paused.
     */
    protected function isPaused(): bool
    {
        if (! Schedule::$pausable) {
            return false;
        }

        if ($this->pausedLastChecked && abs($this->pausedLastChecked->diffInSeconds()) < 1) {
            return $this->paused;
        }

        $this->pausedLastChecked = Date::now();

        return $this->paused = (bool) $this->cache->get('hypervel:schedule:paused', false);
    }

    /**
     * Determine if the schedule run should be interrupted.
     */
    protected function shouldInterrupt(): bool
    {
        if (! Schedule::$interruptible) {
            return false;
        }

        if (! $this->lastChecked) {
            $this->lastChecked = Date::now();
        }

        // The loop and repeating events check more often; avoid a cache round trip on every check.
        if ($this->interrupted || abs($this->lastChecked->diffInSeconds()) < 1) {
            return $this->interrupted;
        }

        $this->lastChecked = Date::now();

        return $this->interrupted = $this->schedule->hasBeenInterruptedSince($this->startedAt);
    }

    /**
     * Drain running tasks on shutdown, or force termination on a second signal.
     */
    protected function listenForSignals(): void
    {
        $this->trap([SIGTERM, SIGINT, SIGQUIT], function (int $signal): void {
            if (! $this->shouldQuit) {
                $this->shouldQuit = true;

                return;
            }

            try {
                $this->releaseRunningEventMutexes();
            } finally {
                // Tasks must not continue running after their overlap mutexes are released.
                posix_kill(posix_getpid(), $signal);
            }
        });
    }

    /**
     * Register a running event for signal cleanup.
     */
    protected function registerRunningEvent(Event $event): void
    {
        $eventId = spl_object_id($event);

        if (isset($this->runningEvents[$eventId])) {
            ++$this->runningEvents[$eventId]['count'];

            return;
        }

        $this->runningEvents[$eventId] = ['event' => $event, 'count' => 1];
    }

    /**
     * Forget a running event after it finishes.
     */
    protected function forgetRunningEvent(Event $event): void
    {
        $eventId = spl_object_id($event);

        if (! isset($this->runningEvents[$eventId])) {
            return;
        }

        if ($this->runningEvents[$eventId]['count'] > 1) {
            --$this->runningEvents[$eventId]['count'];

            return;
        }

        unset($this->runningEvents[$eventId]);
    }

    /**
     * Release mutexes for events that are currently running.
     */
    protected function releaseRunningEventMutexes(): void
    {
        foreach ($this->runningEvents as $runningEvent) {
            $runningEvent['event']->releaseMutexOnTerminationSignal();
        }
    }

    /**
     * Dispatch the scheduled task skipped event when listeners are registered.
     */
    protected function dispatchTaskSkipped(Event $event, ScheduledTaskSkipReason $reason): void
    {
        if ($this->dispatcher->hasListeners(ScheduledTaskSkipped::class)) {
            $this->dispatcher->dispatch(new ScheduledTaskSkipped($event, $reason));
        }
    }
}
