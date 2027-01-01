<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Console\Scheduling;

use Hypervel\Console\Commands\ScheduleRunCommand;
use Hypervel\Console\Events\ScheduledTaskFailed;
use Hypervel\Console\Events\ScheduledTaskFinished;
use Hypervel\Console\Events\ScheduledTaskSkipped;
use Hypervel\Console\Events\ScheduledTaskStarting;
use Hypervel\Console\Scheduling\Event as ScheduledEvent;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Console\Scheduling\ScheduledTaskSkipReason;
use Hypervel\Console\Scheduling\SchedulingMutex;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Carbon;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use ReflectionProperty;

use function is_float;

class ScheduleRunCommandTest extends TestCase
{
    /**
     * @throws BindingResolutionException
     */
    public function testFailingCommandInForegroundTriggersEvent(): void
    {
        Event::fake([
            ScheduledTaskStarting::class,
            ScheduledTaskFinished::class,
            ScheduledTaskFailed::class,
        ]);

        // Create a schedule and add the command
        $schedule = $this->testSchedule();
        $task = $schedule->exec('exit 1')
            ->everyMinute();

        // Allow the task through its filters.
        $task->when(function (): bool {
            return true;
        });

        // Execute the scheduler
        $this->runSchedule($task);

        // Verify the event sequence
        Event::assertDispatched(ScheduledTaskStarting::class);
        Event::assertDispatched(ScheduledTaskFinished::class);
        Event::assertDispatched(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event) use ($task): bool {
            return $event->task === $task
                   && $event->exception->getMessage() === 'Scheduled command [exit 1] failed with exit code [1].'
                   && is_float($event->runtime);
        });
    }

    /**
     * @throws BindingResolutionException
     */
    public function testFailingCommandInBackgroundTriggersEvent(): void
    {
        Event::fake([
            ScheduledTaskStarting::class,
            ScheduledTaskFinished::class,
            ScheduledTaskFailed::class,
        ]);

        // Create a schedule and add the command
        $schedule = $this->testSchedule();
        $task = $schedule->exec('exit 1')
            ->everyMinute()
            ->runInBackground();

        // Allow the task through its filters.
        $task->when(function (): bool {
            return true;
        });

        // Execute the scheduler
        $this->runSchedule($task);

        // Verify the event sequence
        Event::assertDispatched(ScheduledTaskStarting::class);
        Event::assertDispatched(ScheduledTaskFinished::class);
        // Background coroutines remain observable, including the process exit status.
        Event::assertDispatched(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event) use ($task): bool {
            return $event->task === $task
                   && $event->exception->getMessage() === 'Scheduled command [exit 1] failed with exit code [1].';
        });
    }

    /**
     * @throws BindingResolutionException
     */
    public function testSuccessfulCommandDoesNotTriggerEvent(): void
    {
        Event::fake([
            ScheduledTaskStarting::class,
            ScheduledTaskFinished::class,
            ScheduledTaskFailed::class,
        ]);

        // Create a schedule and add the command
        $schedule = $this->testSchedule();
        $task = $schedule->exec('exit 0')
            ->everyMinute();

        // Allow the task through its filters.
        $task->when(function (): bool {
            return true;
        });

        // Execute the scheduler
        $this->runSchedule($task);

        // Verify the event sequence
        Event::assertDispatched(ScheduledTaskStarting::class);
        Event::assertDispatched(ScheduledTaskFinished::class);
        Event::assertNotDispatched(ScheduledTaskFailed::class);
    }

    /**
     * @throws BindingResolutionException
     */
    public function testCommandWithNoExplicitReturnDoesNotTriggerEvent(): void
    {
        Event::fake([
            ScheduledTaskStarting::class,
            ScheduledTaskFinished::class,
            ScheduledTaskFailed::class,
        ]);

        // Create a schedule and add the command that just performs an action without explicit exit
        $schedule = $this->testSchedule();
        $task = $schedule->exec('true')
            ->everyMinute();

        // Allow the task through its filters.
        $task->when(function (): bool {
            return true;
        });

        // Execute the scheduler
        $this->runSchedule($task);

        // Verify the event sequence
        Event::assertDispatched(ScheduledTaskStarting::class);
        Event::assertDispatched(ScheduledTaskFinished::class);
        Event::assertNotDispatched(ScheduledTaskFailed::class);
    }

    /**
     * @throws BindingResolutionException
     */
    public function testSuccessfulCommandInBackgroundDoesNotTriggerEvent(): void
    {
        Event::fake([
            ScheduledTaskStarting::class,
            ScheduledTaskFinished::class,
            ScheduledTaskFailed::class,
        ]);

        // Create a schedule and add the command
        $schedule = $this->testSchedule();
        $task = $schedule->exec('exit 0')
            ->everyMinute()
            ->runInBackground();

        // Allow the task through its filters.
        $task->when(function (): bool {
            return true;
        });

        // Execute the scheduler
        $this->runSchedule($task);

        // Verify the event sequence
        Event::assertDispatched(ScheduledTaskStarting::class);
        Event::assertDispatched(ScheduledTaskFinished::class);
        Event::assertNotDispatched(ScheduledTaskFailed::class);
    }

    public function testOverlappingTaskFinishedEventIndicatesSkipped(): void
    {
        $started = null;
        Event::listen(ScheduledTaskStarting::class, function (ScheduledTaskStarting $event) use (&$started): void {
            $started = $event->task;
            $this->assertNotNull($started->mutex->acquire($started));
        });
        Event::fake([
            ScheduledTaskFinished::class,
            ScheduledTaskFailed::class,
        ]);

        $ran = false;
        $schedule = $this->testSchedule();
        $task = $schedule->call(function () use (&$ran): void {
            $ran = true;
        })->name('test')->withoutOverlapping()->everyMinute();

        $this->runSchedule($task);

        $this->assertSame($task, $started);
        Event::assertDispatched(ScheduledTaskFinished::class, function (ScheduledTaskFinished $event) use ($task): bool {
            return $event->task === $task
                   && $event->task->skippedBecauseOverlapping === true;
        });
        Event::assertNotDispatched(ScheduledTaskFailed::class);
        $this->assertFalse($ran);
    }

    public function testTaskSkippedEventIsDispatchedWhenTaskRanOnAnotherServer(): void
    {
        Event::fake([
            ScheduledTaskStarting::class,
            ScheduledTaskFinished::class,
            ScheduledTaskSkipped::class,
        ]);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->startOfMinute());

        $ran = false;
        $schedule = $this->testSchedule();
        $task = $schedule->call(function () use (&$ran): void {
            $ran = true;
        })->name('test')->onOneServer()->everyMinute();

        $this->app->make(SchedulingMutex::class)->create($task, CarbonImmutable::now());

        $this->runSchedule($task);

        Event::assertDispatched(ScheduledTaskSkipped::class, function (ScheduledTaskSkipped $event) use ($task): bool {
            return $event->task === $task
                   && $event->reason === ScheduledTaskSkipReason::RanOnAnotherServer;
        });
        Event::assertNotDispatched(ScheduledTaskStarting::class);
        Event::assertNotDispatched(ScheduledTaskFinished::class);
        $this->assertFalse($ran);
    }

    public function testTaskSkippedEventIsDispatchedWhenConditionIsNotMet(): void
    {
        Event::fake([ScheduledTaskSkipped::class]);

        $task = $this->testSchedule()->call(fn () => null)->everyMinute()->when(fn () => false);

        $this->runSchedule($task);

        Event::assertDispatched(ScheduledTaskSkipped::class, function (ScheduledTaskSkipped $event) use ($task): bool {
            return $event->task === $task
                   && $event->reason === ScheduledTaskSkipReason::ConditionNotMet;
        });
    }

    /**
     * @throws BindingResolutionException
     */
    public function testCommandWithNoExplicitReturnInBackgroundDoesNotTriggerEvent(): void
    {
        Event::fake([
            ScheduledTaskStarting::class,
            ScheduledTaskFinished::class,
            ScheduledTaskFailed::class,
        ]);

        // Create a schedule and add the command that just performs an action without explicit exit
        $schedule = $this->testSchedule();
        $task = $schedule->exec('true')
            ->everyMinute()
            ->runInBackground();

        // Allow the task through its filters.
        $task->when(function (): bool {
            return true;
        });

        // Execute the scheduler
        $this->runSchedule($task);

        // Verify the event sequence
        Event::assertDispatched(ScheduledTaskStarting::class);
        Event::assertDispatched(ScheduledTaskFinished::class);
        Event::assertNotDispatched(ScheduledTaskFailed::class);
    }

    public function testRepeatEventsDoesNotMutateStartedAt(): void
    {
        CarbonImmutable::setTestNow('2026-03-25 12:00:30');

        $command = new ScheduleRunCommand;
        $this->app->instance(ScheduleRunCommand::class, $command);

        $reflection = new ReflectionProperty($command, 'startedAt');
        // runOnce() uses Date::now(); a mutable date exercises the copy() guard.
        $reflection->setValue($command, Carbon::now());
        $startedAt = $reflection->getValue($command);

        $originalTimestamp = $startedAt->getTimestamp();
        $originalMicro = $startedAt->micro;

        // Call repeatEvents with an empty collection so it exits immediately
        $reflection = new ReflectionMethod($command, 'repeatEvents');
        $command->setHypervel($this->app);

        // Set test time past the minute boundary so the while loop exits immediately
        CarbonImmutable::setTestNow('2026-03-25 12:01:01');
        $reflection->invoke($command, collect());

        // startedAt should not have been mutated to end of minute
        $startedAtAfter = (new ReflectionProperty($command, 'startedAt'))->getValue($command);
        $this->assertEquals($originalTimestamp, $startedAtAfter->getTimestamp());
        $this->assertEquals($originalMicro, $startedAtAfter->micro);
    }

    #[TestWith(['abc'])]
    #[TestWith(['0'])]
    public function testAnUnreadableConcurrencyFailsInsteadOfRunningOneTaskAtATime(string $concurrency): void
    {
        $ran = false;
        $this->testSchedule()->call(function () use (&$ran): void {
            $ran = true;
        })->everyMinute();

        $this->artisan('schedule:run', ['--once' => true, '--concurrency' => $concurrency])->assertFailed();

        $this->assertFalse($ran);
    }

    /**
     * Run one scheduler iteration and join its task coroutine before returning.
     */
    private function runSchedule(ScheduledEvent $task): void
    {
        $coroutineId = null;
        $task->before(function () use (&$coroutineId): void {
            $coroutineId = Coroutine::id();
        });

        try {
            $this->artisan('schedule:run', ['--once' => true])->assertSuccessful();
        } finally {
            if ($coroutineId !== null) {
                Coroutine::join([$coroutineId], 5);
                $this->assertFalse(Coroutine::exists($coroutineId), 'The scheduled task did not finish within five seconds.');
            }
        }
    }

    /**
     * Build a fixture schedule for the command.
     */
    private function testSchedule(): Schedule
    {
        return $this->app->instance(Schedule::class, $this->app->make(Kernel::class)->resolveConsoleSchedule());
    }
}
