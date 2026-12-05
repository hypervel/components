<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Queue\Console\WorkCommand;
use Hypervel\Queue\Worker;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Throwable;

use function Hypervel\Coroutine\run;

class WorkerBlockedLoopRecoveryTest extends TestCase
{
    use VerifiesDoubles;

    protected bool $runTestsInCoroutine = false;

    /**
     * Configure the command's application environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        $config = $app->make('config');
        $config->set('queue.default', 'sync');
        $config->set('cache.default', 'array');
    }

    public function testDaemonStartsRecoveryBeforeTheCommandEntersTheCoroutineRuntime(): void
    {
        $startedOutsideCoroutine = null;
        $worker = Double::for(Worker::class)->strict();
        $worker->expects('withBlockedLoopRecovery')->resolves(static function (Closure $callback) use (&$startedOutsideCoroutine): int {
            $startedOutsideCoroutine = ! Coroutine::inCoroutine();

            return $callback();
        });
        $command = $this->workCommand($worker);

        $this->assertSame(0, $command->run(new ArrayInput([]), new NullOutput));
        $this->assertTrue($startedOutsideCoroutine);
        $this->assertTrue($command->handledInCoroutine);
    }

    public function testSingleJobRunDoesNotStartRecovery(): void
    {
        $command = $this->workCommand(Double::for(Worker::class)->strict());

        $this->assertSame(0, $command->run(new ArrayInput(['--once' => true]), new NullOutput));
        $this->assertTrue($command->handledInCoroutine);
    }

    public function testCommandStartedInsideACoroutineDoesNotStartRecovery(): void
    {
        $command = $this->workCommand(Double::for(Worker::class)->strict());
        $exitCode = null;
        $failure = null;

        // Swoole rejects the process timer here, so the worker must run without it.
        run(static function () use ($command, &$exitCode, &$failure): void {
            try {
                $exitCode = $command->run(new ArrayInput([]), new NullOutput);
            } catch (Throwable $exception) {
                // An exception escaping the coroutine would end the test process.
                $failure = $exception;
            }
        });

        if ($failure !== null) {
            throw $failure;
        }

        $this->assertSame(0, $exitCode);
        $this->assertTrue($command->handledInCoroutine);
    }

    #[TestWith([true], 'timeouts stop the worker')]
    #[TestWith([false], 'timeouts keep the worker running')]
    public function testWorkerBorrowsTheProcessAlarmOnlyWhileTimeoutsStopIt(bool $killOnTimeout): void
    {
        Worker::$killOnTimeout = $killOnTimeout;
        $handler = pcntl_signal_get_handler(SIGALRM);
        // Stand in for an alarm the caller already had pending, such as a test time limit.
        $callerAlarm = pcntl_alarm(60);

        try {
            $handlerDuringCallback = $this->app->make('queue.worker')->withBlockedLoopRecovery(
                static fn (): mixed => pcntl_signal_get_handler(SIGALRM),
            );
            $remaining = pcntl_alarm(0);
        } finally {
            pcntl_alarm($callerAlarm);
        }

        $this->assertSame($killOnTimeout, $handlerDuringCallback !== $handler);
        $this->assertSame($handler, pcntl_signal_get_handler(SIGALRM));
        $this->assertGreaterThanOrEqual(59, $remaining);
    }

    /**
     * Create a work command that records where it runs.
     */
    protected function workCommand(Worker $worker): WorkCommandHandleStub
    {
        $command = new WorkCommandHandleStub(
            $this->app,
            $this->app->make('config'),
            $worker,
            $this->app->make('cache'),
        );
        $command->setHypervel($this->app);

        return $command;
    }
}

class WorkCommandHandleStub extends WorkCommand
{
    public ?bool $handledInCoroutine = null;

    /**
     * Record where the command runs without starting a queue worker.
     */
    public function handle(): ?int
    {
        $this->handledInCoroutine = Coroutine::inCoroutine();

        return self::SUCCESS;
    }
}
