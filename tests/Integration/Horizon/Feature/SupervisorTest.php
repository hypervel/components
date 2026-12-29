<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Horizon\Feature;

use Exception;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Horizon\AutoScaler;
use Hypervel\Horizon\Contracts\HorizonCommandQueue;
use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Horizon\Contracts\SupervisorRepository;
use Hypervel\Horizon\Events\SupervisorLooped;
use Hypervel\Horizon\Events\WorkerProcessRestarting;
use Hypervel\Horizon\MasterSupervisor;
use Hypervel\Horizon\PhpBinary;
use Hypervel\Horizon\Supervisor;
use Hypervel\Horizon\SupervisorCommands\Scale;
use Hypervel\Horizon\SupervisorOptions;
use Hypervel\Horizon\SystemProcessCounter;
use Hypervel\Horizon\WorkerCommandString;
use Hypervel\Horizon\WorkerProcess;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Queue;
use Hypervel\Support\Facades\Redis;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\Commands\FakeCommand;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\Jobs\BasicJob;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\SupervisorThatThrowsException;
use Hypervel\Tests\Integration\Horizon\IntegrationTestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function getmypid;
use function hrtime;
use function realpath;
use function spl_object_id;
use function usleep;

class SupervisorTest extends IntegrationTestCase
{
    use VerifiesDoubles;

    public string $phpBinary;

    public ?Supervisor $supervisor = null;

    /**
     * Set up the worker process environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->phpBinary = PhpBinary::path();
        $this->supervisor = null;
    }

    /**
     * Terminate the worker processes created by the test.
     */
    protected function tearDownInCoroutine(): void
    {
        $this->terminateProcesses();
    }

    #[RequiresPhpExtension('redis')]
    public function testSupervisorCanStartWorkerProcessWithGivenOptions(): void
    {
        Queue::push(new BasicJob);
        $this->assertSame(1, $this->recentJobs());

        $this->supervisor = $supervisor = new Supervisor($this->supervisorOptions());

        $supervisor->scale(1);
        $supervisor->loop();

        $this->wait(function () {
            $this->assertSame('completed', app(JobRepository::class)->getRecent()[0]->status);
        });

        $this->assertCount(1, $supervisor->processes());

        $host = MasterSupervisor::name();
        $this->assertSame(
            "exec {$this->phpBinary} worker.php 'redis' --name='default' --supervisor='{$host}:name' --backoff='0' --max-time=0 --max-jobs=0 --memory=128 --queue='default' --sleep=3 --timeout=60 --tries=0 --rest=0 --concurrency=1",
            $supervisor->processes()[0]->getCommandLine()
        );
    }

    /**
     * Stop all active and terminating worker processes.
     *
     * @throws Throwable
     */
    protected function terminateProcesses(): void
    {
        if (! $this->supervisor) {
            return;
        }

        $processes = $this->supervisor->processes()
            ->concat($this->supervisor->terminatingProcesses()->pluck('process'))
            ->unique(static fn (WorkerProcess $process): int => spl_object_id($process));

        $exception = null;

        $processes->each(function (WorkerProcess $process) use (&$exception): void {
            try {
                $process->kill();
            } catch (Throwable $throwable) {
                $exception ??= $throwable;
            }
        });

        if ($exception !== null) {
            throw $exception;
        }
    }

    public function testSupervisorStartsMultiplePoolsWhenBalancing(): void
    {
        $options = $this->supervisorOptions();
        $options->balance = 'simple';
        $options->queue = 'first,second';
        $this->supervisor = $supervisor = new Supervisor($options);

        $supervisor->scale(2);
        $this->assertCount(2, $supervisor->processes());

        $host = MasterSupervisor::name();

        $this->assertSame(
            "exec {$this->phpBinary} worker.php 'redis' --name='default' --supervisor='{$host}:name' --backoff='0' --max-time=0 --max-jobs=0 --memory=128 --queue='first' --sleep=3 --timeout=60 --tries=0 --rest=0 --concurrency=1",
            $supervisor->processes()[0]->getCommandLine()
        );

        $this->assertSame(
            "exec {$this->phpBinary} worker.php 'redis' --name='default' --supervisor='{$host}:name' --backoff='0' --max-time=0 --max-jobs=0 --memory=128 --queue='second' --sleep=3 --timeout=60 --tries=0 --rest=0 --concurrency=1",
            $supervisor->processes()[1]->getCommandLine()
        );
    }

    public function testSupervisorStartsPoolsWithQueuesWhenBalancingIsOff(): void
    {
        $options = $this->supervisorOptions();
        $options->queue = 'first,second';
        $this->supervisor = $supervisor = new Supervisor($options);

        $supervisor->scale(2);
        $this->assertCount(2, $supervisor->processes());

        $host = MasterSupervisor::name();

        $this->assertSame(
            "exec {$this->phpBinary} worker.php 'redis' --name='default' --supervisor='{$host}:name' --backoff='0' --max-time=0 --max-jobs=0 --memory=128 --queue='first,second' --sleep=3 --timeout=60 --tries=0 --rest=0 --concurrency=1",
            $supervisor->processes()[0]->getCommandLine()
        );

        $this->assertSame(
            "exec {$this->phpBinary} worker.php 'redis' --name='default' --supervisor='{$host}:name' --backoff='0' --max-time=0 --max-jobs=0 --memory=128 --queue='first,second' --sleep=3 --timeout=60 --tries=0 --rest=0 --concurrency=1",
            $supervisor->processes()[1]->getCommandLine()
        );
    }

    public function testRecentJobsAreCorrectlyMaintained(): void
    {
        $id = Queue::push(new BasicJob);
        $this->assertSame(1, $this->recentJobs());

        $this->supervisor = $supervisor = new Supervisor($this->supervisorOptions());

        $supervisor->scale(1);
        $supervisor->loop();

        $this->wait(function () {
            $this->assertSame(1, $this->recentJobs());
        });

        $this->wait(function () use ($id) {
            $this->assertGreaterThan(0, Redis::connection('horizon')->ttl($id));
        });
    }

    public function testSupervisorMonitorsWorkerProcesses(): void
    {
        $this->supervisor = $supervisor = new Supervisor($this->supervisorOptions());
        // Force underlying worker to fail...
        WorkerCommandString::$command = 'php wrong.php';

        // Start the supervisor...
        $supervisor->scale(1);
        $supervisor->loop();

        $this->waitForProcessToExit($supervisor->processes()[0]);

        $supervisor->processes()[0]->restartAgainAt = CarbonImmutable::now()->subMinutes(10);

        // Make sure that the worker attempts restart...
        $restarted = false;
        Event::listen(WorkerProcessRestarting::class, function () use (&$restarted) {
            $restarted = true;
        });

        $supervisor->loop();
        $supervisor->loop();
        $supervisor->loop();

        $this->assertTrue($restarted);
    }

    public function testExceptionsAreCaughtAndHandledDuringLoop(): void
    {
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report');
        $this->app->instance(ExceptionHandler::class, $exceptions);

        $this->supervisor = $supervisor = new SupervisorThatThrowsException($this->supervisorOptions());

        $supervisor->loop();
    }

    public function testLoopPropagatesCancellation(): void
    {
        $supervisor = new Supervisor($this->supervisorOptions());
        $supervisor->working = false;
        $cancellation = new CanceledException;
        Event::listen(SupervisorLooped::class, static fn () => throw $cancellation);

        $this->expectExceptionObject($cancellation);

        $supervisor->loop();
    }

    // A missing registration lets the signal's default action end the process, so run it apart from the suite.
    #[RunInSeparateProcess]
    public function testProcessSignalsControlTheSupervisorThroughItsRegisteredHandlers(): void
    {
        $supervisor = new class($this->supervisorOptions()) extends Supervisor {
            public function listen(): void
            {
                $this->listenForSignals();
            }

            public function stopListening(): void
            {
                $this->stopListeningForSignals();
            }

            public function deliver(int $signal): void
            {
                posix_kill(getmypid(), $signal);

                $deadline = hrtime(true) + 2_000_000_000;

                while ($this->pendingSignals === [] && hrtime(true) < $deadline) {
                    usleep(1000);
                }

                $this->processPendingSignals();
            }

            public function exitStatus(): ?int
            {
                return $this->exitStatus;
            }
        };

        $supervisor->listen();

        try {
            $supervisor->deliver(SIGUSR2);
            $this->assertFalse($supervisor->working);

            $supervisor->deliver(SIGCONT);
            $this->assertTrue($supervisor->working);

            $supervisor->deliver(SIGUSR2);
            $supervisor->deliver(SIGUSR1);
            $this->assertTrue($supervisor->working);
            $this->assertNull($supervisor->exitStatus());

            $supervisor->deliver(SIGTERM);
            $this->assertFalse($supervisor->working);
            $this->assertSame(0, $supervisor->exitStatus());
        } finally {
            $supervisor->stopListening();
        }
    }

    public function testSupervisorInformationIsPersisted(): void
    {
        $this->supervisor = $supervisor = new Supervisor($options = $this->supervisorOptions());
        $options->balance = 'simple';
        $options->queue = 'default,another';

        $supervisor->scale(2);

        $supervisor->loop();

        $this->wait(function () use ($supervisor) {
            $record = app(SupervisorRepository::class)->find($supervisor->name);
            $this->assertSame('running', $record->status);
            $this->assertSame(2, collect($record->processes)->sum());
            $this->assertSame(2, $record->processes['redis:default,another']);
            $this->assertTrue(isset($record->pid));
            $this->assertSame('redis', $record->options['connection']);
        });

        $supervisor->pause();
        $supervisor->loop();

        $this->wait(function () use ($supervisor) {
            $record = app(SupervisorRepository::class)->find($supervisor->name);
            $this->assertSame('paused', $record->status);
        });
    }

    public function testSupervisorRepositoryReturnsNullIfNoSupervisorExistsWithGivenName(): void
    {
        $repository = app(SupervisorRepository::class);

        $this->assertNull($repository->find('nothing'));
    }

    public function testProcessesCanBeScaledUp(): void
    {
        $this->supervisor = $supervisor = new Supervisor($options = $this->supervisorOptions());
        $options->balance = 'simple';

        $supervisor->scale(2);
        $supervisor->loop();

        $this->wait(function () use ($supervisor) {
            $this->assertCount(2, $supervisor->processes());
            $this->assertTrue($supervisor->processes()[0]->isRunning());
            $this->assertTrue($supervisor->processes()[1]->isRunning());
        });
    }

    public function testProcessesCanBeScaledDown(): void
    {
        $this->supervisor = $supervisor = new Supervisor($options = $this->supervisorOptions());
        $options->balance = 'simple';
        $options->sleep = 0;

        $supervisor->scale(3);
        $supervisor->loop();

        $this->wait(function () use ($supervisor) {
            $this->assertCount(3, $supervisor->processes());
            $this->assertTrue($supervisor->processes()->every->isRunning());
        });

        $supervisor->scale(1);
        $supervisor->loop();

        $this->wait(function () use ($supervisor) {
            $this->assertCount(1, $supervisor->processes());
            $this->assertTrue($supervisor->processes()[0]->isRunning());
        });

        retry(200, function () use ($supervisor) {
            $this->assertCount(0, $supervisor->terminatingProcesses());
        }, 50);
    }

    public function testSupervisorCanRestartProcesses(): void
    {
        $this->supervisor = $supervisor = new Supervisor($this->supervisorOptions());

        $supervisor->scale(1);
        $supervisor->loop();
        usleep(100 * 1000);

        $pid = $supervisor->processes()[0]->getPid();
        $oldProcess = $supervisor->processes()[0];

        $supervisor->restart();
        usleep(100 * 1000);

        $this->assertNotEquals($pid, $supervisor->processes()[0]->getPid());

        $oldProcess->stop();
        $supervisor->processes()->each->stop();
    }

    #[RequiresPhpExtension('redis')]
    public function testProcessesCanBePausedAndContinued(): void
    {
        $options = $this->supervisorOptions();
        $options->sleep = 0;
        $this->supervisor = $supervisor = new Supervisor($options);

        $supervisor->scale(1);
        $supervisor->loop();
        $this->assertTrue($supervisor->processPools[0]->working);
        usleep(1100 * 1000);

        $supervisor->pause();
        $this->assertFalse($supervisor->processPools[0]->working);
        usleep(1100 * 1000);

        Queue::push(new BasicJob);
        usleep(1100 * 1000);

        $this->assertSame(1, $this->recentJobs());

        $supervisor->continue();
        $this->assertTrue($supervisor->processPools[0]->working);

        $this->wait(function () {
            $this->assertSame('completed', app(JobRepository::class)->getRecent()[0]->status);
        });
    }

    public function testDeadProcessesAreNotRestartedWhenPaused(): void
    {
        $this->supervisor = $supervisor = new Supervisor($this->supervisorOptions());

        $supervisor->scale(1);
        $supervisor->loop();

        $this->waitForProcessToStart($supervisor->processes()->first());

        $process = $supervisor->processes()->first();
        $process->stop();
        $supervisor->pause();

        $supervisor->loop();

        $this->wait(function () use ($process) {
            $this->assertFalse($process->isRunning());
        });
    }

    public function testSupervisorProcessesCanBeTerminated(): void
    {
        $this->supervisor = $supervisor = new Supervisor($options = $this->supervisorOptions());
        $options->sleep = 0;

        $supervisor->scale(1);
        $supervisor->loop();

        $process = $supervisor->processes()->first();
        $this->wait(function () use ($process) {
            $this->assertTrue($process->isRunning());
        });

        $process->terminate();

        retry(200, function () use ($process) {
            $this->assertFalse($process->isRunning());
        }, 50);
    }

    public function testSupervisorCanPruneTerminatingProcessesAndReturnTotalProcessCount(): void
    {
        $this->supervisor = $supervisor = new Supervisor($options = $this->supervisorOptions());
        $options->sleep = 0;

        $supervisor->scale(1);
        $this->assertCount(1, $supervisor->processes());

        $supervisor->scale(0);

        $this->assertSame(0, $supervisor->pruneAndGetTotalProcesses());
    }

    public function testTerminatingProcessesThatAreStuckAreHardStopped(): void
    {
        $this->supervisor = $supervisor = new Supervisor($options = $this->supervisorOptions());
        $options->timeout = 0;
        $options->sleep = 0;

        $supervisor->scale(1);
        $supervisor->loop();

        $this->waitForProcessToStart($supervisor->processes()->first());

        $process = $supervisor->processes()->first();
        $supervisor->processPools[0]->markForTermination($process);
        $supervisor->terminatingProcesses();

        $this->assertFalse($process->isRunning());
    }

    public function testSupervisorProcessTerminatesAllWorkersAndExitsOnFullTermination(): void
    {
        $this->supervisor = $supervisor = new Supervisor($this->supervisorOptions());

        $supervisor->scale(1);
        usleep(100 * 1000);

        $supervisor->persist();
        $supervisor->terminate();

        // Assert that the supervisor is removed...
        $this->assertNull(app(SupervisorRepository::class)->find($supervisor->name));
    }

    public function testSupervisorLoopProcessesPendingSupervisorCommands(): void
    {
        $this->supervisor = $supervisor = new Supervisor($this->supervisorOptions());

        $supervisor->scale(1);
        usleep(100 * 1000);

        app(HorizonCommandQueue::class)->push(
            $supervisor->name,
            FakeCommand::class,
            ['foo' => 'bar']
        );

        // Loop twice to make sure command is only called once...
        $supervisor->loop();
        $supervisor->loop();

        $command = app(FakeCommand::class);

        $this->assertSame(1, $command->processCount);
        $this->assertEquals($supervisor, $command->supervisor);
        $this->assertEquals(['foo' => 'bar'], $command->options);
    }

    public function testSupervisorShouldStartPausedWorkersWhenPausedAndScaling(): void
    {
        $options = $this->supervisorOptions();
        $options->sleep = 0;
        $this->supervisor = $supervisor = new Supervisor($options);

        $supervisor->scale(1);
        usleep(100 * 1000);

        app(HorizonCommandQueue::class)->push(
            $supervisor->name,
            Scale::class,
            ['scale' => 2]
        );
        $supervisor->pause();
        usleep(250 * 1000);

        $supervisor->loop();

        $this->assertSame(2, $supervisor->totalProcessCount());

        Queue::push(new BasicJob);
        usleep(500 * 1000);

        $this->assertSame(1, $this->recentJobs());
    }

    public function testAutoScalerIsCalledOnLoopWhenAutoScaling(): void
    {
        $options = $this->supervisorOptions();
        $options->autoScale = true;
        $this->supervisor = $supervisor = new Supervisor($options);

        // Mock the scaler...
        $autoScaler = Double::for(AutoScaler::class)->strict();
        $autoScaler->expects('scale')->with(Argument::same($supervisor));
        $this->app->singleton(AutoScaler::class, fn () => $autoScaler);

        // Start the supervisor...
        $supervisor->scale(1);

        $supervisor->loop();

        // Call twice to make sure cool down works...
        $supervisor->loop();
    }

    public function testAutoScalerIsNotCalledOnLoopDuringCooldown(): void
    {
        $options = $this->supervisorOptions();
        $options->autoScale = true;
        $this->supervisor = $supervisor = new Supervisor($options);

        // Start the supervisor...
        $supervisor->scale(1);

        $time = CarbonImmutable::create();

        $this->assertNull($supervisor->lastAutoScaled);

        $supervisor->lastAutoScaled = null;
        CarbonImmutable::setTestNow($time);
        $supervisor->loop();
        $this->assertTrue($supervisor->lastAutoScaled->eq(CarbonImmutable::now()));

        $supervisor->lastAutoScaled = $time;
        CarbonImmutable::setTestNow($time->addSeconds($supervisor->options->balanceCooldown - 0.01));
        $supervisor->loop();
        $this->assertTrue($supervisor->lastAutoScaled->eq($time));

        $supervisor->lastAutoScaled = $time;
        CarbonImmutable::setTestNow($time->addSeconds($supervisor->options->balanceCooldown));
        $supervisor->loop();
        $this->assertTrue($supervisor->lastAutoScaled->eq(CarbonImmutable::now()));

        $supervisor->lastAutoScaled = $time;
        CarbonImmutable::setTestNow($time->addSeconds($supervisor->options->balanceCooldown + 0.01));
        $supervisor->loop();
        $this->assertTrue($supervisor->lastAutoScaled->eq(CarbonImmutable::now()));
    }

    public function testSupervisorWithDuplicateNameCantBeStarted(): void
    {
        $this->expectException(Exception::class);

        $options = $this->supervisorOptions();
        $this->supervisor = $supervisor = new Supervisor($options);
        $supervisor->persist();
        $anotherSupervisor = new Supervisor($options);

        $anotherSupervisor->monitor();
    }

    public function testSupervisorProcessesCanBeCountedExternally(): void
    {
        SystemProcessCounter::$command = 'worker.php';
        $options = $this->supervisorOptions();
        $prefix = $options->name;
        $options->name .= ' high [10]';
        $options->balance = 'simple';
        $this->supervisor = $supervisor = new Supervisor($options);

        $supervisor->scale(3);
        $supervisor->loop();

        $this->wait(function () use ($supervisor) {
            $this->assertSame(3, $supervisor->totalSystemProcessCount());
        });

        $this->assertSame(0, app(SystemProcessCounter::class)->get($prefix));
    }

    public function testSupervisorStateIsPersistedBeforeLoopedEvent(): void
    {
        $this->supervisor = $supervisor = new Supervisor($this->supervisorOptions());
        $supervisor->working = false;
        $observedStatus = null;
        Event::listen(SupervisorLooped::class, function () use ($supervisor, &$observedStatus): void {
            $observedStatus = app(SupervisorRepository::class)->find($supervisor->name)?->status;
        });

        $supervisor->loop();

        $this->assertSame('paused', $observedStatus);
    }

    public function testSupervisorDoesNotStartWorkersUntilLoopedAndActive(): void
    {
        SystemProcessCounter::$command = 'worker.php';
        $this->supervisor = $supervisor = new Supervisor($options = $this->supervisorOptions());
        $options->balance = 'simple';

        $supervisor->scale(3);

        $this->assertSame(0, $supervisor->totalSystemProcessCount());

        $supervisor->working = false;
        $supervisor->loop();

        $this->assertSame(0, $supervisor->totalSystemProcessCount());

        $supervisor->working = true;
        $supervisor->loop();

        $this->wait(function () use ($supervisor) {
            $this->assertCount(3, $supervisor->processes());
            $this->assertTrue($supervisor->processes()->every->isRunning());
        });
    }

    /**
     * Create options for the fixture worker.
     */
    public function supervisorOptions(): SupervisorOptions
    {
        return tap(new SupervisorOptions(MasterSupervisor::name() . ':name', 'redis'), function ($options) {
            $options->directory = realpath(__DIR__ . '/../Fixtures');
            WorkerCommandString::$command = 'exec ' . $this->phpBinary . ' worker.php';
        });
    }

    /**
     * Wait until the worker process is running.
     */
    protected function waitForProcessToStart(WorkerProcess $process): void
    {
        $this->wait(function () use ($process) {
            $this->assertTrue($process->isRunning());
        });
    }

    /**
     * Wait until the worker process exits with a status.
     */
    protected function waitForProcessToExit(WorkerProcess $process): void
    {
        $this->wait(function () use ($process) {
            $this->assertTrue($process->isStarted());
            $this->assertFalse($process->isRunning());
            $this->assertNotNull($process->getExitCode());
        });
    }
}
