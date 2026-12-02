<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Horizon\Feature;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Horizon\Events\UnableToLaunchProcess;
use Hypervel\Horizon\Events\WorkerProcessRestarting;
use Hypervel\Horizon\WorkerProcess;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Event;
use Hypervel\Tests\Integration\Horizon\IntegrationTestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use ReflectionMethod;
use Symfony\Component\Process\Process;

class WorkerProcessTest extends IntegrationTestCase
{
    use VerifiesDoubles;

    public function testWorkerProcessSkipsOptionalEventsWhenTheyHaveNoListeners(): void
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(WorkerProcessRestarting::class)->returns(false);
        $events->expects('hasListeners')->with(UnableToLaunchProcess::class)->returns(false);
        $events->expects('dispatch')->never();
        $this->app->instance('events', $events);

        $restartProcess = Double::for(Process::class)->strict();
        // Symfony's destructor calls stop() even for these unstarted process doubles.
        $restartProcess->allows('stop')->with(0.0);
        $restartProcess->expects('isStarted')->returns(true);
        $restartProcess->expects('start');
        $restartWorker = new WorkerProcess($restartProcess);
        $restartWorker->handleOutputUsing(static function (): void {
        });
        (new ReflectionMethod(WorkerProcess::class, 'restart'))->invoke($restartWorker);

        $failedProcess = Double::for(Process::class)->strict();
        $failedProcess->allows('stop')->with(0.0);
        $failedProcess->expects('isRunning')->times(2)->returns(false);
        $failedWorker = new WorkerProcess($failedProcess);
        $failedWorker->restartAgainAt = CarbonImmutable::now()->subSecond();
        (new ReflectionMethod(WorkerProcess::class, 'cooldown'))->invoke($failedWorker);
    }

    public function testKillStopsARunningProcessImmediately(): void
    {
        $timeouts = [];
        $process = Double::for(Process::class)->strict();
        $process->expects('isRunning')->returns(true);
        $process->allows('stop')->resolves(static function (float $timeout) use (&$timeouts): int {
            $timeouts[] = $timeout;

            return 0;
        });

        (new WorkerProcess($process))->kill();

        // Check kill() before Symfony's destructor makes its own stop() call.
        $this->assertSame([0.0], $timeouts);
    }

    public function testWorkerProcessFiresEventIfStoppedProcessCantBeRestarted(): void
    {
        Event::fake();
        $process = Process::fromShellCommandline('exit 1');
        $workerProcess = new WorkerProcess($process);
        CarbonImmutable::setTestNow($time = CarbonImmutable::create(2026, 1, 1, 0, 0, 0));

        try {
            $workerProcess->start(function () {
            });
            $this->waitForProcessToExit($process);

            CarbonImmutable::setTestNow($time->addSeconds(2));
            $workerProcess->monitor();
            $workerProcess->stop();

            Event::assertDispatched(WorkerProcessRestarting::class);
            Event::assertDispatched(UnableToLaunchProcess::class);
        } finally {
            $workerProcess->kill();
            CarbonImmutable::setTestNow();
        }
    }

    public function testProcessIsNotRestartedDuringCooldownPeriod(): void
    {
        Event::fake();

        $process = Process::fromShellCommandline('exit 1');
        $workerProcess = new WorkerProcess($process);
        CarbonImmutable::setTestNow($time = CarbonImmutable::create(2026, 1, 1, 0, 0, 0));

        try {
            $workerProcess->start(function () {
            });
            $this->waitForProcessToExit($process);

            CarbonImmutable::setTestNow($time->addSeconds(2));
            $workerProcess->monitor();
            $this->waitForProcessToExit($process);

            $workerProcess->monitor();
            $workerProcess->stop();

            Event::assertDispatched(WorkerProcessRestarting::class);
            $this->assertCount(1, Event::dispatched(WorkerProcessRestarting::class));
        } finally {
            $workerProcess->kill();
            CarbonImmutable::setTestNow();
        }
    }

    public function testProcessIsRestartedAfterCooldownPeriod(): void
    {
        Event::fake();

        $process = Process::fromShellCommandline('exit 1');
        $workerProcess = new WorkerProcess($process);
        CarbonImmutable::setTestNow($time = CarbonImmutable::create(2026, 1, 1, 0, 0, 0));

        try {
            $workerProcess->start(function () {
            });
            $this->waitForProcessToExit($process);

            CarbonImmutable::setTestNow($time->addSeconds(2));
            $workerProcess->monitor();
            $this->assertTrue($workerProcess->coolingDown());
            $this->waitForProcessToExit($process);

            CarbonImmutable::setTestNow($time->addMinutes(3));
            $this->assertFalse($workerProcess->coolingDown());

            $workerProcess->monitor();
            $workerProcess->stop();

            Event::assertDispatched(WorkerProcessRestarting::class);
            $this->assertCount(2, Event::dispatched(WorkerProcessRestarting::class));
        } finally {
            $workerProcess->kill();
            CarbonImmutable::setTestNow();
        }
    }

    protected function waitForProcessToExit(Process $process): void
    {
        $this->wait(function () use ($process) {
            $this->assertTrue($process->isStarted());
            $this->assertFalse($process->isRunning());
            $this->assertNotNull($process->getExitCode());
        });
    }
}
