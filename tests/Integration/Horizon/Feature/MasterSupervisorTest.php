<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Horizon\Feature;

use Exception;
use Hypervel\Coroutine\SignalRegistry;
use Hypervel\Horizon\Contracts\HorizonCommandQueue;
use Hypervel\Horizon\Contracts\MasterSupervisorRepository;
use Hypervel\Horizon\Events\MasterSupervisorLooped;
use Hypervel\Horizon\MasterSupervisor;
use Hypervel\Horizon\MasterSupervisorCommands\AddSupervisor;
use Hypervel\Horizon\PhpBinary;
use Hypervel\Horizon\SupervisorOptions;
use Hypervel\Horizon\SupervisorProcess;
use Hypervel\Horizon\WorkerCommandString;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Redis;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\Commands\FakeMasterCommand;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\EternalSupervisor;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\SupervisorProcessWithFakeRestart;
use Hypervel\Tests\Integration\Horizon\IntegrationTestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Process\Process;

use function array_column;
use function json_decode;
use function realpath;

class MasterSupervisorTest extends IntegrationTestCase
{
    use VerifiesDoubles;

    public function testNamesCanBeCustomized(): void
    {
        MasterSupervisor::determineNameUsing(function () {
            return 'test-name';
        });

        $master = new MasterSupervisor;

        $this->assertStringStartsWith('test-name', $master->name);
        $this->assertStringStartsWith('test-name', $master->name());
        $this->assertStringStartsWith('test-name', $master->name());
    }

    #[DataProvider('terminalExitCodes')]
    public function testMasterProcessMarksTerminalExitsAsDeadAndRemovesThem(int $exitCode): void
    {
        $process = Double::for(Process::class)->strict();
        // Symfony's destructor stops the process even when no real process was started.
        $process->allows('stop')->with(0.0);
        $master = new MasterSupervisor;
        $master->working = true;
        $master->supervisors[] = $supervisorProcess = new SupervisorProcess(
            $this->supervisorOptions(),
            $process
        );

        $process->allows('isStarted')->returns(true);
        $process->allows('isRunning')->returns(false);
        $process->allows('getExitCode')->returns($exitCode);

        $master->loop();

        $this->assertTrue($supervisorProcess->dead);
        $this->assertCount(0, $master->supervisors);
    }

    /**
     * Get exit codes that stop a supervisor permanently.
     */
    public static function terminalExitCodes(): array
    {
        // Exit 13 is caught by the duplicate-supervisor branch before dontRestartOn.
        return [[0], [2], [13]];
    }

    #[DataProvider('restartableExitCodes')]
    public function testMasterProcessRestartsUnexpectedExits(?int $exitCode): void
    {
        $process = Double::for(Process::class)->strict();
        $process->allows('stop')->with(0.0);
        $master = new MasterSupervisor;
        $master->working = true;
        $master->supervisors[] = $supervisorProcess = new SupervisorProcessWithFakeRestart(
            $this->supervisorOptions(),
            $process
        );

        $process->allows('isStarted')->returns(true);
        $process->allows('isRunning')->returns(false);
        $process->allows('getExitCode')->returns($exitCode);

        $master->loop();

        $this->assertTrue($supervisorProcess->dead);
        $commands = Redis::connection('horizon')->lrange(
            'commands:' . MasterSupervisor::commandQueueFor(MasterSupervisor::name()),
            0,
            -1
        );

        $this->assertCount(1, $commands);
        $command = (object) json_decode($commands[0], true);

        $this->assertCount(0, $master->supervisors);
        $this->assertSame(AddSupervisor::class, $command->command);
        $this->assertSame('default', $command->options['queue']);
    }

    /**
     * Get exit codes that allow restarting a supervisor.
     */
    public static function restartableExitCodes(): array
    {
        return [[null], [1], [12], [50]];
    }

    public function testMasterProcessRestartsProcessesThatNeverStarted(): void
    {
        $process = Double::for(Process::class)->strict();
        $process->allows('stop')->with(0.0);
        $master = new MasterSupervisor;
        $master->working = true;
        $master->supervisors[] = $supervisorProcess = new SupervisorProcessWithFakeRestart(
            $this->supervisorOptions(),
            $process
        );

        $process->allows('isStarted')->returns(false);

        $master->loop();

        $this->assertFalse($supervisorProcess->dead);
        $this->assertCount(1, $master->supervisors);
        $this->assertTrue($supervisorProcess->wasRestarted);
    }

    public function testMasterProcessStartsUnstartedProcessesWhenUnpaused(): void
    {
        $process = Double::for(Process::class)->strict();
        $process->allows('stop')->with(0.0);
        $master = new MasterSupervisor;
        $master->supervisors[] = $supervisorProcess = new SupervisorProcessWithFakeRestart(
            $this->supervisorOptions(),
            $process
        );

        $process->allows('isStarted')->returns(false);
        $process->allows('isRunning')->returns(false);

        $master->loop();

        $this->assertFalse($supervisorProcess->dead);
        $this->assertCount(1, $master->supervisors);
        $this->assertTrue($supervisorProcess->wasRestarted);
    }

    public function testMasterProcessLoopProcessesPendingCommands(): void
    {
        $master = new MasterSupervisor;
        $master->working = true;

        resolve(HorizonCommandQueue::class)->push(
            $master->commandQueue(),
            FakeMasterCommand::class,
            ['foo' => 'bar']
        );

        // Loop twice to make sure command is only called once...
        $master->loop();
        $master->loop();

        // In Hypervel, we use the singleton pattern by default.
        $command = resolve(FakeMasterCommand::class);

        $this->assertSame(1, $command->processCount);
        $this->assertEquals($master, $command->master);
        $this->assertEquals(['foo' => 'bar'], $command->options);
    }

    public function testPendingCommandsAreDrainedInOrder(): void
    {
        $commands = resolve(HorizonCommandQueue::class);
        $commands->push('master', 'pause');
        $commands->push('master', 'continue');

        $this->assertSame(['pause', 'continue'], array_column($commands->pending('master'), 'command'));
        $this->assertSame([], $commands->pending('master'));
    }

    public function testMasterProcessInformationIsPersisted(): void
    {
        $process = Double::for(Process::class)->strict();
        $process->allows('stop')->with(0.0);
        $master = new MasterSupervisor;
        $master->working = true;
        $master->supervisors[] = new SupervisorProcess($this->supervisorOptions(), $process);
        $process->allows('isStarted')->returns(true);
        $process->allows('isRunning')->returns(true);
        $process->allows('signal');

        $master->loop();

        $masterRecord = resolve(MasterSupervisorRepository::class)->find($master->name);

        $this->assertNotNull($masterRecord->pid);
        $this->assertEquals([MasterSupervisor::name() . ':name'], $masterRecord->supervisors);
        $this->assertSame('running', $masterRecord->status);

        $master->pause();
        $master->loop();

        $masterRecord = resolve(MasterSupervisorRepository::class)->find($master->name);
        $this->assertSame('paused', $masterRecord->status);
    }

    public function testLoopPropagatesCancellation(): void
    {
        $master = new MasterSupervisor;
        $master->working = false;
        $cancellation = new CanceledException;
        Event::listen(MasterSupervisorLooped::class, static fn () => throw $cancellation);

        $this->expectExceptionObject($cancellation);

        $master->loop();
    }

    public function testMasterStateIsPersistedBeforeLoopedEvent(): void
    {
        $master = new MasterSupervisor;
        $master->working = false;
        $observedStatus = null;
        Event::listen(MasterSupervisorLooped::class, function () use ($master, &$observedStatus): void {
            $observedStatus = resolve(MasterSupervisorRepository::class)->find($master->name)?->status;
        });

        $master->loop();

        $this->assertSame('paused', $observedStatus);
    }

    public function testMasterProcessShouldNotAllowDuplicateMasterProcessOnSameMachine(): void
    {
        $this->expectException(Exception::class);

        $master = new MasterSupervisor;
        $master->working = true;
        $master2 = new MasterSupervisor;
        $master2->working = true;

        $master->persist();
        $master->monitor();
    }

    public function testSupervisorRepositoryReturnsNullIfNoSupervisorExistsWithGivenName(): void
    {
        $repository = resolve(MasterSupervisorRepository::class);

        $this->assertNull($repository->find('nothing'));
    }

    public function testSupervisorProcessTerminatesAllWorkersAndExitsOnFullTermination(): void
    {
        $master = new MasterSupervisor;
        $master->working = true;

        $master->persist();
        $master->terminate();

        // Assert that the supervisor is removed...
        $this->assertNull(resolve(MasterSupervisorRepository::class)->find($master->name));
    }

    public function testMasterForwardsWaitEvenWhenOtherTerminationRequestsArePending(): void
    {
        $master = new class extends MasterSupervisor {
            public function listen(): void
            {
                $this->listenForSignals();
            }
        };
        $signals = Double::for(SignalRegistry::class)->strict();
        $signals->expects('register')->with($master, Argument::any(), Argument::capture($handle));
        $this->app->instance(SignalRegistry::class, $signals);

        $process = Double::for(Process::class)->strict();
        $process->allows('stop')->with(0.0);
        $process->expects('signal')->with(SIGQUIT);
        $process->allows('isRunning')->returns(false);
        $master->supervisors[] = new SupervisorProcess($this->supervisorOptions(), $process);

        $master->listen();
        $handle(SIGTERM);
        $handle(SIGQUIT);
        $master->requestTermination();
        $master->loop();
    }

    public function testSupervisorContinuesTerminationIfSupervisorsTakeTooLong(): void
    {
        $master = new MasterSupervisor;
        $master->working = true;

        $master->supervisors = collect([$supervisor = new EternalSupervisor]);

        $master->persist();
        $master->terminate();

        $this->assertTrue($supervisor->killed);
    }

    public function testLiteralZeroMasterNameIsPreservedInTheCommandQueue(): void
    {
        $this->assertSame('master:0', MasterSupervisor::commandQueueFor('0'));
        $this->assertSame(MasterSupervisor::commandQueue(), MasterSupervisor::commandQueueFor(''));
        $this->assertSame(MasterSupervisor::commandQueue(), MasterSupervisor::commandQueueFor());
    }

    /**
     * Create options for the fixture worker.
     */
    protected function supervisorOptions(): SupervisorOptions
    {
        return tap(new SupervisorOptions(MasterSupervisor::name() . ':name', 'redis'), function ($options) {
            $phpBinary = PhpBinary::path();
            $options->directory = realpath(__DIR__ . '/../Fixtures');

            WorkerCommandString::$command = 'exec ' . $phpBinary . ' worker.php';
        });
    }
}
