<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console\Scheduling;

use DateTimeImmutable;
use Hypervel\Bus\Queueable;
use Hypervel\Console\Command;
use Hypervel\Console\Events\ScheduledTaskFailed;
use Hypervel\Console\Events\ScheduledTaskFinished;
use Hypervel\Console\Scheduling\CacheAware;
use Hypervel\Console\Scheduling\CacheEventMutex;
use Hypervel\Console\Scheduling\CacheSchedulingMutex;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Console\Scheduling\SchedulingMutex;
use Hypervel\Container\Container;
use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Events\Dispatcher as EventDispatcher;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\ProcessUtils;
use Hypervel\Tests\Console\Fixtures\FakeCacheFactory;
use Hypervel\Tests\Console\Fixtures\FakeEventMutex;
use Hypervel\Tests\Queue\Fixtures\JobToTestWithSchedule;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Process\Process;

use function array_column;
use function Hypervel\Coroutine\parallel;
use function json_decode;
use function usleep;

enum ScheduleTestQueueStringEnum: string
{
    case High = 'high-priority';
    case Low = 'low-priority';
}

enum ScheduleTestQueueIntEnum: int
{
    case Priority1 = 1;
    case Priority2 = 2;
}

enum ScheduleTestQueueUnitEnum
{
    case default;
    case emails;
}

enum ScheduleTestCacheStoreEnum: string
{
    case Redis = 'redis';
    case File = 'file';
}

enum ScheduleTestCacheStoreIntEnum: int
{
    case Store1 = 1;
    case Store2 = 2;
}

class ScheduleTest extends TestCase
{
    use VerifiesDoubles;

    protected Container $container;

    protected EventMutex $eventMutex;

    protected DoubleInterface&SchedulingMutex $schedulingMutex;

    protected function setUp(): void
    {
        parent::setUp();

        $this->container = new Application;
        Container::setInstance($this->container);
        $this->eventMutex = new FakeEventMutex;
        $this->container->instance(EventMutex::class, $this->eventMutex);
        $this->schedulingMutex = Double::for(SchedulingMutex::class)->strict();
        $this->container->instance(SchedulingMutex::class, $this->schedulingMutex);
    }

    #[DataProvider('jobHonoursDisplayNameIfMethodExistsProvider')]
    public function testJobHonoursDisplayNameIfMethodExists(object $job, string $jobName): void
    {
        $schedule = new Schedule;
        $scheduledJob = $schedule->job($job);
        $this->assertSame($jobName, $scheduledJob->description);
        $this->assertFalse($this->container->resolved(JobToTestWithSchedule::class));
    }

    public static function jobHonoursDisplayNameIfMethodExistsProvider(): array
    {
        $job = new class implements ShouldQueue {
            public function displayName(): string
            {
                return 'testJob-123';
            }
        };

        return [
            [new JobToTestWithSchedule, JobToTestWithSchedule::class],
            [$job, 'testJob-123'],
        ];
    }

    public function testJobIsNotInstantiatedIfSuppliedAsClassname(): void
    {
        $schedule = new Schedule;
        $scheduledJob = $schedule->job(JobToTestWithSchedule::class);
        $this->assertSame(JobToTestWithSchedule::class, $scheduledJob->description);
        $this->assertFalse($this->container->resolved(JobToTestWithSchedule::class));
    }

    public function testSynchronousJobResolvesToAFreshInstanceForEachFiring(): void
    {
        $dispatched = [];
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('dispatchNow')->times(2)
            ->resolves(function (ScheduleTestMutableJob $job) use (&$dispatched): void {
                self::assertFalse($job->handled);

                $dispatched[] = $job;
                $job->handled = true;
            });

        $this->container->instance(Dispatcher::class, $dispatcher);
        $this->container->instance('files', new Filesystem);

        ScheduleTestMutableJob::$constructions = 0;

        try {
            $event = (new Schedule)->job(ScheduleTestMutableJob::class);
            $event->run($this->container);
            $event->run($this->container);

            $constructions = ScheduleTestMutableJob::$constructions;
        } finally {
            ScheduleTestMutableJob::$constructions = 0;
        }

        self::assertCount(2, $dispatched);
        self::assertNotSame($dispatched[0], $dispatched[1]);
        self::assertSame([1, 2], array_column($dispatched, 'construction'));
        self::assertSame(2, $constructions);
    }

    public function testExplicitlySharedClassStringJobIsDispatchedAsTheRegisteredInstance(): void
    {
        $job = new ScheduleTestMutableJob;
        ScheduleTestMutableJob::$constructions = 0;
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('dispatchNow')
            ->resolves(static function (object $dispatched) use ($job): void {
                self::assertSame($job, $dispatched);
            });

        $this->container->instance(ScheduleTestMutableJob::class, $job);
        $this->container->instance(Dispatcher::class, $dispatcher);
        $this->container->instance('files', new Filesystem);

        (new Schedule)->job(ScheduleTestMutableJob::class)->run($this->container);
    }

    public function testSuppliedQueuedJobIsDispatchedAsProvided(): void
    {
        $job = new ScheduleTestQueuedJob;
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('dispatch')
            ->resolves(static function (object $dispatched) use ($job): void {
                self::assertSame($job, $dispatched);
                self::assertSame('connection-name', $dispatched->connection);
                self::assertSame('queue-name', $dispatched->queue);
            });

        $this->container->instance(Dispatcher::class, $dispatcher);
        $this->container->instance('files', new Filesystem);

        (new Schedule)->job($job, 'queue-name', 'connection-name')->run($this->container);
    }

    public function testQueuedClassStringDoesNotRetainQueueStateAcrossEvents(): void
    {
        $dispatched = [];
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('dispatch')->times(2)
            ->resolves(static function (object $job) use (&$dispatched): void {
                $dispatched[] = $job;
            });

        $this->container->instance(Dispatcher::class, $dispatcher);
        $this->container->instance('files', new Filesystem);

        $schedule = new Schedule;
        $first = $schedule->job(ScheduleTestQueuedJob::class, 'first');
        $second = $schedule->job(ScheduleTestQueuedJob::class);

        $first->run($this->container);
        $second->run($this->container);

        self::assertNotSame($dispatched[0], $dispatched[1]);
        self::assertSame('first', $dispatched[0]->queue);
        self::assertNull($dispatched[1]->queue);
    }

    public function testItCanFilterEventsByEnvironments(): void
    {
        $schedule = new Schedule;
        $schedule->job(JobToTestWithSchedule::class)->environments('production')->daily();
        $schedule->command('inspire')->environments(['staging', 'production'])->everyMinute();
        $schedule->command('foobar', ['a' => 'b'])->environments(['local', 'uat'])->everyMinute();
        $schedule->command('foobar')->hourly();

        $filteredEvents = $schedule->eventsForEnvironments(['production', 'staging']);

        $this->assertCount(3, $filteredEvents);

        $this->assertSame(JobToTestWithSchedule::class, $filteredEvents[0]->description);
        $this->assertSame(['production'], $filteredEvents[0]->environments);
        $this->assertSame('0 0 * * *', $filteredEvents[0]->expression);

        $this->assertSame('inspire', $filteredEvents[1]->command);
        $this->assertSame(['staging', 'production'], $filteredEvents[1]->environments);
        $this->assertSame('* * * * *', $filteredEvents[1]->expression);

        $this->assertSame('foobar', $filteredEvents[2]->command);
        $this->assertSame([], $filteredEvents[2]->environments);
        $this->assertSame('0 * * * *', $filteredEvents[2]->expression);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDueEventsAtUsesGivenTime(bool $alwaysOnOneServer): void
    {
        Schedule::alwaysOnOneServer($alwaysOnOneServer);
        $appDouble = Double::for(ApplicationContract::class, override: true)->strict();
        $app = $appDouble->instance();
        $appDouble->allows('isDownForMaintenance')->returns(false);
        $appDouble->allows('environment')->returns('production');

        try {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-29 13:00:00'));

            $schedule = new Schedule;
            $schedule->command('reports:generate')->dailyAt('13:00');

            self::assertCount(0, $schedule->dueEventsAt($app, CarbonImmutable::parse('2026-05-29 12:59:59')));
            $dueEvents = $schedule->dueEventsAt($app, CarbonImmutable::parse('2026-05-29 13:00:00'));
            self::assertCount(1, $dueEvents);
            self::assertSame($alwaysOnOneServer, $dueEvents->first()->onOneServer);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function testJobAcceptsStringBackedEnumForQueueAndConnection(): void
    {
        $schedule = new Schedule;

        // Should not throw - enums are accepted
        $scheduledJob = $schedule->job(
            JobToTestWithSchedule::class,
            ScheduleTestQueueStringEnum::High,
            ScheduleTestQueueStringEnum::Low
        );

        self::assertSame(JobToTestWithSchedule::class, $scheduledJob->description);
    }

    public function testJobAcceptsUnitEnumForQueueAndConnection(): void
    {
        $schedule = new Schedule;

        $scheduledJob = $schedule->job(
            JobToTestWithSchedule::class,
            ScheduleTestQueueUnitEnum::default,
            ScheduleTestQueueUnitEnum::emails
        );

        self::assertSame(JobToTestWithSchedule::class, $scheduledJob->description);
    }

    public function testJobAcceptsIntegerBackedEnumForQueueAndConnection(): void
    {
        $schedule = new Schedule;

        $scheduledJob = $schedule->job(
            JobToTestWithSchedule::class,
            ScheduleTestQueueIntEnum::Priority1,
            ScheduleTestQueueIntEnum::Priority2
        );

        self::assertSame(JobToTestWithSchedule::class, $scheduledJob->description);
    }

    public function testUseCacheAcceptsStringBackedEnum(): void
    {
        $eventMutex = Double::for(EventMutex::class, CacheAware::class)->strict();
        $eventMutex->expects('useStore')->with('redis');

        $schedulingMutex = Double::for(SchedulingMutex::class, CacheAware::class)->strict();
        $schedulingMutex->expects('useStore')->with('redis');

        $this->container->instance(EventMutex::class, $eventMutex);
        $this->container->instance(SchedulingMutex::class, $schedulingMutex);

        $schedule = new Schedule;
        $schedule->useCache(ScheduleTestCacheStoreEnum::Redis);
    }

    public function testUseCacheAcceptsIntegerBackedEnum(): void
    {
        $eventMutex = Double::for(EventMutex::class, CacheAware::class)->strict();
        $eventMutex->expects('useStore')->with('1');

        $schedulingMutex = Double::for(SchedulingMutex::class, CacheAware::class)->strict();
        $schedulingMutex->expects('useStore')->with('1');

        $this->container->instance(EventMutex::class, $eventMutex);
        $this->container->instance(SchedulingMutex::class, $schedulingMutex);

        $schedule = new Schedule;
        $schedule->useCache(ScheduleTestCacheStoreIntEnum::Store1);
    }

    public function testMutexCanReceiveCustomStore(): void
    {
        $cache = new FakeCacheFactory;
        $this->container->instance(EventMutex::class, $eventMutex = new CacheEventMutex($cache));
        $this->container->instance(SchedulingMutex::class, $schedulingMutex = new CacheSchedulingMutex($cache));

        $schedule = new Schedule;
        $schedule->useCache('test');

        $this->assertSame('test', $eventMutex->store);
        $this->assertSame('test', $schedulingMutex->store);
    }

    public function testServerShouldRunCachesMutexResultOnlyWithinSameMinute(): void
    {
        $schedule = new Schedule;
        $event = new Event($this->eventMutex, 'php artisan inspire');
        $firstMinute = new DateTimeImmutable('2024-01-01 12:30:00');
        $sameMinute = new DateTimeImmutable('2024-01-01 12:30:45');
        $nextMinute = new DateTimeImmutable('2024-01-01 12:31:00');
        $sameNextMinute = new DateTimeImmutable('2024-01-01 12:31:30');

        $this->schedulingMutex
            ->expects('create')
            ->with(Argument::same($event), Argument::same($firstMinute))
            ->returns(true);

        $this->schedulingMutex
            ->expects('create')
            ->with(Argument::same($event), Argument::same($nextMinute))
            ->returns(false);

        $this->assertTrue($schedule->serverShouldRun($event, $firstMinute));
        $this->assertTrue($schedule->serverShouldRun($event, $sameMinute));
        $this->assertFalse($schedule->serverShouldRun($event, $nextMinute));
        $this->assertFalse($schedule->serverShouldRun($event, $sameNextMinute));
    }

    public function testExecCreatesNewCommand(): void
    {
        $schedule = new Schedule;
        $schedule->exec('path/to/command');
        $schedule->exec('path/to/command -f --foo="bar"');
        $schedule->exec('path/to/command', ['-f']);
        $schedule->exec('path/to/command', ['--foo' => 'bar']);
        $schedule->exec('path/to/command', ['-f', '--foo' => 'bar']);
        $schedule->exec('path/to/command', ['--title' => 'A "real" test']);
        $schedule->exec('path/to/command', [['one', 'two']]);
        $schedule->exec('path/to/command', ['-1 minute']);
        $schedule->exec('path/to/command', ['foo' => ['bar', 'baz']]);
        $schedule->exec('path/to/command', ['--foo' => ['bar', 'baz']]);
        $schedule->exec('path/to/command', ['-F' => ['bar', 'baz']]);
        $schedule->exec('path/to/command', ['--id' => [1, 2]]);

        $events = $schedule->events();
        $this->assertSame('path/to/command', $events[0]->command);
        $this->assertSame('path/to/command -f --foo="bar"', $events[1]->command);
        $this->assertSame('path/to/command -f', $events[2]->command);
        $this->assertSame("path/to/command --foo='bar'", $events[3]->command);
        $this->assertSame("path/to/command -f --foo='bar'", $events[4]->command);
        $this->assertSame("path/to/command --title='A \"real\" test'", $events[5]->command);
        $this->assertSame("path/to/command 'one' 'two'", $events[6]->command);
        $this->assertSame("path/to/command '-1 minute'", $events[7]->command);
        $this->assertSame("path/to/command 'bar' 'baz'", $events[8]->command);
        $this->assertSame("path/to/command --foo='bar' --foo='baz'", $events[9]->command);
        $this->assertSame("path/to/command -F 'bar' -F 'baz'", $events[10]->command);
        $this->assertSame("path/to/command --id='1' --id='2'", $events[11]->command);
    }

    public function testExecLeavesFlagsAndNumbersUnquoted(): void
    {
        $schedule = new Schedule;
        $event = $schedule->exec('path/to/command', ['--force', '-v', '--queue=default', '--tries' => 3, '--delay' => '1.5']);

        $this->assertSame('path/to/command --force -v --queue=default --tries=3 --delay=1.5', $event->command);
    }

    #[TestWith([['--payload; printf INJECTED'], ['--payload; printf INJECTED']], 'flag value with a separator')]
    #[TestWith([["--force\nprintf INJECTED"], ["--force\nprintf INJECTED"]], 'flag value with a newline')]
    #[TestWith([['--name' => '--value $(printf INJECTED)'], ['--name=--value $(printf INJECTED)']], 'named value starting with dashes')]
    #[TestWith([['--id' => "1\nprintf INJECTED"], ["--id=1\nprintf INJECTED"]], 'number with a newline')]
    #[TestWith([['--name; printf INJECTED' => 'value'], ['--name; printf INJECTED=value']], 'name with a separator')]
    #[TestWith([['--name `printf INJECTED`' => ['one', 'two']], ['--name `printf INJECTED`=one', '--name `printf INJECTED`=two']], 'long array name')]
    #[TestWith([['-n; printf INJECTED' => ['one']], ['-n; printf INJECTED', 'one']], 'short array name')]
    public function testExecParametersReachTheCommandAsLiteralArguments(array $parameters, array $expected): void
    {
        $command = ProcessUtils::escapeArgument(PHP_BINARY) . ' -r ' . ProcessUtils::escapeArgument('echo json_encode(array_slice($argv, 1));') . ' --';
        $event = (new Schedule)->exec($command, $parameters);

        $process = Process::fromShellCommandline($event->command);
        $process->mustRun();

        $this->assertSame($expected, json_decode($process->getOutput(), true));
    }

    public function testExecCreatesNewCommandWithTimezone(): void
    {
        $schedule = new Schedule('UTC');
        $schedule->exec('path/to/command');
        $events = $schedule->events();
        $this->assertSame('UTC', $events[0]->timezone);

        $schedule = new Schedule('Asia/Tokyo');
        $schedule->exec('path/to/command');
        $events = $schedule->events();
        $this->assertSame('Asia/Tokyo', $events[0]->timezone);
    }

    public function testCommandCreatesNewArtisanCommand(): void
    {
        // Hypervel runs commands in-process via the Kernel (no shell spawning),
        // so command names are stored without the php/artisan binary prefix.
        $schedule = new Schedule;
        $schedule->command('queue:listen');
        $schedule->command('queue:listen --tries=3');
        $schedule->command('queue:listen', ['--tries' => 3]);

        $events = $schedule->events();
        $this->assertSame('queue:listen', $events[0]->command);
        $this->assertSame('queue:listen --tries=3', $events[1]->command);
        $this->assertSame('queue:listen --tries=3', $events[2]->command);
    }

    public function testCommandSchedulesPlainSymfonyCommandInstance(): void
    {
        $schedule = new Schedule;
        $event = $schedule->command(new SymfonyCommand('plain:command'));

        $this->assertSame('plain:command', $event->command);
    }

    public function testCreateNewArtisanCommandUsingCommandClass(): void
    {
        $schedule = new Schedule;
        $schedule->command(ScheduleTestCommandStub::class, ['--force']);

        $events = $schedule->events();
        $this->assertSame('foo:bar --force', $events[0]->command);
    }

    public function testCreateNewArtisanCommandUsingCommandClassObject(): void
    {
        $command = new class extends Command {
            protected ?string $signature = 'foo:bar';

            public function handle(): void
            {
            }
        };

        $schedule = new Schedule;
        $schedule->command($command, ['--force']);

        $events = $schedule->events();
        $this->assertSame('foo:bar --force', $events[0]->command);
    }

    public function testItUsesCommandDescriptionAsEventDescription(): void
    {
        $schedule = new Schedule;
        $event = $schedule->command(ScheduleTestCommandStub::class);
        $this->assertSame('This is a description about the command', $event->description);
    }

    public function testUndescribedCommandKeepsItsNaturalDescriptionAndSummary(): void
    {
        $schedule = new Schedule;
        $event = $schedule->command(ScheduleTestUndescribedCommandStub::class);

        $this->assertNull($event->description);
        $this->assertSame('foo:undescribed', $event->getSummaryForDisplay());
        $this->assertSame('foo:undescribed', $event->name('')->getSummaryForDisplay());
    }

    public function testUndescribedCommandKeepsPendingGroupDescription(): void
    {
        $schedule = new Schedule;

        $schedule->description('Group description')->group(function (Schedule $schedule): void {
            $schedule->command(ScheduleTestUndescribedCommandStub::class);
        });

        $this->assertSame('Group description', $schedule->events()[0]->description);
    }

    public function testDescribedCommandOverridesPendingGroupDescription(): void
    {
        $schedule = new Schedule;

        $schedule->description('Group description')->group(function (Schedule $schedule): void {
            $schedule->command(ScheduleTestCommandStub::class);
        });

        $this->assertSame('This is a description about the command', $schedule->events()[0]->description);
    }

    public function testItShouldBePossibleToOverwriteTheDescription(): void
    {
        $schedule = new Schedule;
        $event = $schedule->command(ScheduleTestCommandStub::class)
            ->description('This is an alternative description');
        $this->assertSame('This is an alternative description', $event->description);
    }

    public function testCallCreatesNewJobWithTimezone(): void
    {
        $schedule = new Schedule('UTC');
        $schedule->call('path/to/command');
        $events = $schedule->events();
        $this->assertSame('UTC', $events[0]->timezone);

        $schedule = new Schedule('Asia/Tokyo');
        $schedule->call('path/to/command');
        $events = $schedule->events();
        $this->assertSame('Asia/Tokyo', $events[0]->timezone);
    }

    public function testJobSetsNameBeforeGroupAttributesAreMerged(): void
    {
        $schedule = new Schedule;
        $scheduleJob = static function (Schedule $schedule): void {
            $schedule->job(JobToTestWithSchedule::class);
        };
        $schedule->withoutOverlapping()->group($scheduleJob);
        $schedule->name('')->group($scheduleJob);

        $events = $schedule->events();
        $this->assertSame(JobToTestWithSchedule::class, $events[0]->description);
        $this->assertTrue($events[0]->withoutOverlapping);
        $this->assertNull($events[1]->description);
    }

    public function testItCanAddAttributesToEvents(): void
    {
        $schedule = new Schedule;

        $event = $schedule->command('inspire')
            ->withAttributes(['team' => 'platform'])
            ->withAttributes(['labels' => ['maintenance']]);

        $this->assertSame([
            'team' => 'platform',
            'labels' => ['maintenance'],
        ], $event->attributes);
    }

    public function testItCanAddAttributesToPendingEvents(): void
    {
        $schedule = new Schedule;

        $schedule->withAttributes(['team' => 'platform'])->command('inspire');
        $schedule->command('queue:work');

        $events = $schedule->events();

        $this->assertSame(['team' => 'platform'], $events[0]->attributes);
        $this->assertSame([], $events[1]->attributes);
    }

    public function testEventsDoNotRunOnOneServerByDefault(): void
    {
        $schedule = new Schedule;

        $schedule->command('inspire')->everyMinute();

        $this->assertFalse($schedule->events()[0]->onOneServer);
    }

    public function testEveryEventMayRunOnOneServer(): void
    {
        Schedule::alwaysOnOneServer();

        $schedule = new Schedule;

        $schedule->command('inspire')->everyMinute();
        $schedule->job(JobToTestWithSchedule::class)->daily();
        $schedule->call(fn () => null)->name('prune')->hourly();
        $schedule->call(fn () => null)->hourly();

        [$command, $job, $closure, $unnamedClosure] = $schedule->events();

        $this->assertTrue($command->onOneServer);
        $this->assertTrue($job->onOneServer);
        $this->assertTrue($closure->onOneServer);
        $this->assertFalse($unnamedClosure->onOneServer);
    }

    public function testWhenTaskRunsLongerThan(): void
    {
        $this->container->instance(DispatcherContract::class, $events = new EventDispatcher($this->container));

        $schedule = new Schedule;
        $task = $schedule->command('inspire');

        $called = false;

        $schedule->whenTaskRunsLongerThan(5, function () use (&$called) {
            $called = true;
        });

        $events->dispatch(new ScheduledTaskFinished($task, 1.0));

        $this->assertFalse($called);

        $events->dispatch(new ScheduledTaskFinished($task, 10.0));

        $this->assertTrue($called);
    }

    public function testWhenTaskRunsLongerThanHandlesFailedTasks(): void
    {
        $this->container->instance(DispatcherContract::class, $events = new EventDispatcher($this->container));

        $schedule = new Schedule;
        $task = $schedule->command('inspire');

        $called = false;

        $schedule->whenTaskRunsLongerThan(5, function () use (&$called) {
            $called = true;
        });

        $events->dispatch(new ScheduledTaskFailed($task, new RuntimeException));

        $this->assertFalse($called);

        $events->dispatch(new ScheduledTaskFailed($task, new RuntimeException, 10.0));

        $this->assertTrue($called);
    }

    public function testWhenTaskRunsLongerThanHandlesForegroundCommandsFailingWithNonZeroExitCodeOnce(): void
    {
        $this->container->instance(DispatcherContract::class, $events = new EventDispatcher($this->container));

        $schedule = new Schedule;
        $task = $schedule->command('inspire');

        $calls = 0;

        $schedule->whenTaskRunsLongerThan(5, function () use (&$calls): void {
            ++$calls;
        });

        $task->exitCode = 1;

        $events->dispatch(new ScheduledTaskFinished($task, 10.0));
        $events->dispatch(new ScheduledTaskFailed($task, new RuntimeException, 10.0));

        $this->assertSame(1, $calls);
    }

    public function testWhenTaskRunsLongerThanHandlesBackgroundCommandsFailingWithNonZeroExitCode(): void
    {
        $this->container->instance(DispatcherContract::class, $events = new EventDispatcher($this->container));

        $schedule = new Schedule;
        $task = $schedule->command('inspire')->runInBackground();

        $calls = 0;

        $schedule->whenTaskRunsLongerThan(5, function () use (&$calls): void {
            ++$calls;
        });

        $task->exitCode = 1;

        $events->dispatch(new ScheduledTaskFinished($task, 10.0));

        $this->assertSame(1, $calls);

        // Hypervel observes background exit codes and follows Finished with Failed in the same coroutine.
        $events->dispatch(new ScheduledTaskFailed($task, new RuntimeException, 10.0));

        $this->assertSame(1, $calls);
    }

    public function testWhenTaskRunsLongerThanReportsEachConcurrentRunOnce(): void
    {
        $this->container->instance(DispatcherContract::class, $events = new EventDispatcher($this->container));

        $schedule = new Schedule;
        $task = $schedule->command('inspire');

        $calls = 0;

        $schedule->whenTaskRunsLongerThan(5, function () use (&$calls): void {
            ++$calls;
        });

        // A failing run dispatches ScheduledTaskFailed after ScheduledTaskFinished.
        $run = function () use ($events, $task): void {
            $events->dispatch(new ScheduledTaskFinished($task, 10.0));
            usleep(5000);
            $events->dispatch(new ScheduledTaskFailed($task, new RuntimeException, 10.0));
        };

        parallel([$run, $run]);

        $this->assertSame(2, $calls);
    }

    public function testWithoutInterruptionPollingDisablesPauseAndInterruptChecks(): void
    {
        Schedule::withoutInterruptionPolling();

        $this->assertFalse(Schedule::$pausable);
        $this->assertFalse(Schedule::$interruptible);
    }

    public function testFlushStateResetsSchedulerDefaults(): void
    {
        Schedule::withoutInterruptionPolling();
        Schedule::alwaysOnOneServer();

        Schedule::flushState();

        $this->assertTrue(Schedule::$pausable);
        $this->assertTrue(Schedule::$interruptible);
        $this->assertFalse(Schedule::$alwaysOnOneServer);
    }
}

class ScheduleTestCommandStub extends Command
{
    protected ?string $signature = 'foo:bar';

    protected string $description = 'This is a description about the command';

    public function handle(): void
    {
    }
}

class ScheduleTestUndescribedCommandStub extends Command
{
    protected ?string $signature = 'foo:undescribed';

    public function handle(): void
    {
    }
}

class ScheduleTestMutableJob
{
    public static int $constructions = 0;

    public readonly int $construction;

    public bool $handled = false;

    public function __construct()
    {
        $this->construction = ++static::$constructions;
    }
}

class ScheduleTestQueuedJob implements ShouldQueue
{
    use Queueable;
}
