<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use Closure;
use ErrorException;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Queue\Console\WorkCommand;
use Hypervel\Queue\Worker;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use Swoole\Timer;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Throwable;

use function hrtime;
use function Hypervel\Coroutine\run;
use function is_callable;
use function pcntl_async_signals;
use function pcntl_signal;
use function pcntl_signal_get_handler;
use function restore_error_handler;
use function set_error_handler;
use function usleep;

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

    #[TestWith([true, SIG_DFL, true], 'timeouts stop the worker')]
    #[TestWith([false, SIG_DFL, false], 'timeouts keep the worker running')]
    #[TestWith([true, SIG_IGN, false], 'another caller owns the signal')]
    public function testWorkerInstallsRecoveryOnlyWhenItCanOwnTheTimer(bool $killOnTimeout, int $handler, bool $expected): void
    {
        Worker::$killOnTimeout = $killOnTimeout;
        $previous = pcntl_signal_get_handler(SIGVTALRM);
        pcntl_signal(SIGVTALRM, $handler);

        try {
            $installed = $this->app->make('queue.worker')->withBlockedLoopRecovery(
                static fn (): bool => is_callable(pcntl_signal_get_handler(SIGVTALRM)),
            );

            $this->assertSame($expected, $installed);
            $this->assertSame($handler, pcntl_signal_get_handler(SIGVTALRM));
        } finally {
            pcntl_signal(SIGVTALRM, $previous);
        }
    }

    public function testRecoveryDoesNotShortenAnUnhookedSleep(): void
    {
        $elapsed = 0;

        $this->app->make('queue.worker')->withBlockedLoopRecovery(static function () use (&$elapsed): void {
            run(static function () use (&$elapsed): void {
                $start = hrtime(true);
                usleep(1_300_000);
                $elapsed = hrtime(true) - $start;
            }, SWOOLE_HOOK_ALL & ~SWOOLE_HOOK_SLEEP);
        });

        $this->assertGreaterThanOrEqual(1_200_000_000, $elapsed);
    }

    #[RunInSeparateProcess]
    public function testRejectedTimerRestoresTheCallersSignalState(): void
    {
        $previous = pcntl_async_signals(false);
        $timer = Timer::after(60_000, static fn () => null);
        set_error_handler(static fn (int $level, string $message): never => throw new ErrorException($message, severity: $level));

        try {
            try {
                $this->app->make('queue.worker')->withBlockedLoopRecovery(static fn () => null);
                $this->fail('Swoole accepted conflicting timers.');
            } catch (ErrorException $exception) {
                $this->assertStringContainsString('alarm', $exception->getMessage());
            }

            $this->assertFalse(pcntl_async_signals());
            $this->assertSame(SIG_DFL, pcntl_signal_get_handler(SIGVTALRM));
        } finally {
            restore_error_handler();
            Timer::clear($timer);
            pcntl_async_signals($previous);
        }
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
