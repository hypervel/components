<?php

declare(strict_types=1);

namespace Hypervel\Tests\Process;

use Carbon\CarbonInterval;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Process\InvokedProcess as InvokedProcessContract;
use Hypervel\Contracts\Process\ProcessResult;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Pool\ConnectionLease;
use Hypervel\Database\Pool\ConnectionLeaseState;
use Hypervel\Process\Exceptions\ProcessFailedException;
use Hypervel\Process\Exceptions\ProcessIdleTimedOutException;
use Hypervel\Process\Exceptions\ProcessTimedOutException;
use Hypervel\Process\Factory;
use Hypervel\Process\FakeInvokedProcess;
use Hypervel\Process\FakeProcessDescription;
use Hypervel\Process\InvokedProcess;
use Hypervel\Process\InvokedProcessPool;
use Hypervel\Process\PendingProcess;
use Hypervel\Process\Pipe;
use Hypervel\Process\Pool;
use Hypervel\Process\ProcessState;
use Hypervel\Support\Collection;
use Hypervel\Support\Traits\GuardsProcessOutput;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use OutOfBoundsException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine as SwooleCoroutine;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeoutException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process as SymfonyProcess;
use Throwable;

use function array_shift;
use function count;
use function dirname;
use function gc_collect_cycles;
use function implode;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function usleep;

class ProcessTest extends TestCase
{
    use VerifiesDoubles;

    public function testSuccessfulProcess(): void
    {
        $factory = new Factory;
        $result = $factory->path(__DIR__)->run('ls');

        $this->assertInstanceOf(ProcessResult::class, $result);
        $this->assertTrue($result->successful());
        $this->assertFalse($result->failed());
        $this->assertEquals(0, $result->exitCode());
        $this->assertStringContainsString('ProcessTest.php', $result->output());
        $this->assertSame('', $result->errorOutput());

        $result->throw();
        $result->throwIf(true);
    }

    public function testProcessPool(): void
    {
        $factory = new Factory;

        $pool = $factory->pool(function (Pool $pool): array {
            return [
                $pool->path(__DIR__)->command('ls'),
                $pool->path(__DIR__)->command('ls'),
            ];
        });

        $results = $pool->start()->wait();

        $this->assertTrue($results[0]->successful());
        $this->assertTrue($results[1]->successful());

        $this->assertStringContainsString('ProcessTest.php', $results[0]->output());
        $this->assertStringContainsString('ProcessTest.php', $results[1]->output());

        $this->assertTrue($results->successful());
    }

    public function testPoolAndPipeAcceptCallablesThatAreNotClosures(): void
    {
        $factory = new Factory;
        $factory->fake(['*' => 'done']);

        $callback = new class {
            public function __invoke(Pipe|Pool $processes): void
            {
                $processes->command('ls');
            }
        };

        $this->assertSame("done\n", $factory->pool($callback)->start()->wait()[0]->output());
        $this->assertSame("done\n", $factory->concurrently($callback)[0]->output());
        $this->assertSame("done\n", $factory->pipe($callback)->output());
    }

    public function testEmptyProcessPoolReturnsEmptyResults(): void
    {
        $pool = (new Factory)->pool(static function (): void {
        })->start();

        $this->assertCount(0, $pool);
        $this->assertCount(0, $pool->wait()->collect());
    }

    #[TestWith([false, false], 'owner returns')]
    #[TestWith([true, false], 'owner is canceled')]
    #[TestWith([false, true], 'explicitly detached')]
    public function testAsynchronousProcessFollowsItsOwningCoroutine(bool $cancel, bool $detached): void
    {
        $ready = new Channel(1);
        $process = null;
        $owner = Coroutine::create(static function () use ($ready, $cancel, $detached): void {
            $process = (new Factory)->options(['create_new_console' => $detached])
                ->start([PHP_BINARY, '-r', 'usleep(5000000);']);
            // Observe the child without retaining the discarded facade handle.
            $ready->push((new ReflectionProperty(InvokedProcess::class, 'process'))->getValue($process));
            unset($process);

            if ($cancel) {
                usleep(5000000);
            }
        });

        try {
            $process = $ready->pop(2);
            $this->assertInstanceOf(SymfonyProcess::class, $process);

            if ($cancel) {
                SwooleCoroutine::cancel($owner);
            }

            Coroutine::join([$owner], 2);
            $this->assertFalse(Coroutine::exists($owner));
            $this->assertSame($detached, $process->isRunning());
        } finally {
            if (Coroutine::exists($owner)) {
                SwooleCoroutine::cancel($owner);
                Coroutine::join([$owner], 2);
            }

            if ($process instanceof SymfonyProcess) {
                $process->stop(0);
            }

            $ready->close();
        }
    }

    public function testCoroutineCleanupDoesNotRetainCompletedProcesses(): void
    {
        for ($index = 0; $index < 3; ++$index) {
            $process = (new Factory)->start([PHP_BINARY, '-r', 'echo "done";']);
            $this->assertSame('done', $process->wait()->output());
            unset($process);
        }

        $this->assertCount(0, ProcessState::current()->processes);
    }

    public function testForkedCoroutineDoesNotInheritProcessOwnership(): void
    {
        $process = (new Factory)->start([PHP_BINARY, '-r', 'usleep(5000000);']);
        $ready = new Channel(1);

        try {
            $child = Coroutine::fork(static function () use ($ready): void {
                $inherited = CoroutineContext::get(ProcessState::CONTEXT_KEY);
                (new Factory)->start([PHP_BINARY, '-r', 'echo "child";'])->wait();
                $ready->push($inherited);
            });

            $this->assertNull($ready->pop(2));
            Coroutine::join([$child], 2);
            $this->assertTrue($process->running());
        } finally {
            if (isset($child) && Coroutine::exists($child)) {
                SwooleCoroutine::cancel($child);
                Coroutine::join([$child], 2);
            }

            $process->stop(0);
            $ready->close();
        }
    }

    public function testProcessPoolFailed(): void
    {
        $factory = new Factory;

        $factory->fake([
            'cat *' => $factory->result(exitCode: 1),
        ]);

        $pool = $factory->pool(function ($pool) {
            return [
                $pool->path(__DIR__)->command('ls'),
                $pool->path(__DIR__)->command('cat test'),
            ];
        });

        $results = $pool->start()->wait();

        $this->assertTrue($results[0]->successful());
        $this->assertTrue($results[1]->failed());

        $this->assertTrue($results->failed());
    }

    public function testInvokedProcessPoolCount(): void
    {
        $factory = new Factory;

        $pool = $factory->pool(function ($pool) {
            return [
                $pool->path(__DIR__)->command('ls'),
                $pool->path(__DIR__)->command('ls'),
            ];
        })->start();

        $this->assertCount(2, $pool);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([true, true], 'wrapped cleanup cancellation')]
    public function testProcessPoolRollsBackProcessesStartedBeforeCreationFailure(bool $cleanupIsCanceled, bool $wrapped = false): void
    {
        $factory = new class extends Factory {
            /** @var list<PendingProcess> */
            public array $pendingProcesses = [];

            public function newPendingProcess(): PendingProcess
            {
                return array_shift($this->pendingProcesses);
            }
        };
        $cleanupFailure = $cleanupIsCanceled ? new CanceledException('Rollback canceled.') : null;
        if ($wrapped) {
            $cleanupFailure = new RuntimeException('Rollback cleanup failed.', previous: $cleanupFailure);
        }
        $startedProcess = new class($cleanupFailure) extends FakeInvokedProcess {
            /**
             * Create a started child with optional cleanup cancellation.
             */
            public function __construct(private ?Throwable $failure)
            {
                parent::__construct('first', (new FakeProcessDescription)->runsFor(iterations: 10));
            }

            /**
             * Stop the child before raising its configured cleanup failure.
             */
            public function stop(float $timeout = 10, ?int $signal = null): ?int
            {
                $result = parent::stop($timeout, $signal);

                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return $result;
            }
        };
        $creationFailure = new RuntimeException('Unable to start the second process.');
        $factory->pendingProcesses = [
            new class($factory, $startedProcess) extends PendingProcess {
                public function __construct(Factory $factory, protected InvokedProcessContract $invokedProcess)
                {
                    parent::__construct($factory);
                }

                public function start(array|string|null $command = null, ?callable $output = null): InvokedProcessContract
                {
                    return $this->invokedProcess;
                }
            },
            new class($factory, $creationFailure) extends PendingProcess {
                public function __construct(Factory $factory, protected RuntimeException $failure)
                {
                    parent::__construct($factory);
                }

                public function start(array|string|null $command = null, ?callable $output = null): InvokedProcessContract
                {
                    throw $this->failure;
                }
            },
        ];

        try {
            $factory->pool(function ($pool): void {
                $pool->command('first');
                $pool->command('second');
            })->start();

            $this->fail('The pool creation failure was not thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cleanupFailure ?? $creationFailure, $exception);
        }

        $this->assertFalse($startedProcess->running());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([true, true], 'wrapped cleanup cancellation')]
    public function testProcessPoolWaitStopsEverySiblingAndPreservesCancellationPrecedence(bool $cleanupIsCanceled, bool $wrapped = false): void
    {
        $waitFailure = new RuntimeException('Unable to wait for the first process.');
        $cleanupFailure = $cleanupIsCanceled
            ? new CanceledException('Stopping the first process was canceled.')
            : new RuntimeException('Unable to stop the first process.');
        if ($wrapped) {
            $cleanupFailure = new RuntimeException('Stop cleanup failed.', previous: $cleanupFailure);
        }
        $failingProcess = new class($waitFailure, $cleanupFailure) extends FakeInvokedProcess {
            public bool $stopAttempted = false;

            public function __construct(
                protected RuntimeException $waitFailure,
                protected Throwable $cleanupFailure
            ) {
                parent::__construct('first', (new FakeProcessDescription)->runsFor(iterations: 10));
            }

            public function wait(?callable $output = null): ProcessResult
            {
                throw $this->waitFailure;
            }

            public function stop(float $timeout = 10, ?int $signal = null): ?int
            {
                $this->stopAttempted = true;
                parent::stop($timeout, $signal);

                throw $this->cleanupFailure;
            }
        };
        $siblingProcess = new class extends FakeInvokedProcess {
            public bool $stopAttempted = false;

            public function __construct()
            {
                parent::__construct('second', (new FakeProcessDescription)->runsFor(iterations: 10));
            }

            public function stop(float $timeout = 10, ?int $signal = null): ?int
            {
                $this->stopAttempted = true;

                return parent::stop($timeout, $signal);
            }
        };
        $pool = new InvokedProcessPool([$failingProcess, $siblingProcess]);

        try {
            $pool->wait();

            $this->fail('The pool wait failure was not thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cleanupIsCanceled ? $cleanupFailure : $waitFailure, $exception);
        }

        $this->assertTrue($failingProcess->stopAttempted);
        $this->assertTrue($siblingProcess->stopAttempted);
        $this->assertFalse($siblingProcess->running());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([true, true], 'wrapped cleanup cancellation')]
    public function testProcessPoolStopContinuesAfterARunningCheckFailure(bool $cleanupIsCanceled, bool $wrapped = false): void
    {
        $runningFailure = new RuntimeException('Unable to inspect the first process.');
        $cleanupFailure = $cleanupIsCanceled ? new CanceledException('Stopping the process was canceled.') : null;
        if ($wrapped) {
            $cleanupFailure = new RuntimeException('Stop cleanup failed.', previous: $cleanupFailure);
        }
        $failingProcess = new class($runningFailure, $cleanupFailure) extends FakeInvokedProcess {
            public bool $stopAttempted = false;

            public function __construct(protected RuntimeException $failure, private ?Throwable $cleanupFailure)
            {
                parent::__construct('first', (new FakeProcessDescription)->runsFor(iterations: 10));
            }

            public function running(): bool
            {
                throw $this->failure;
            }

            public function stop(float $timeout = 10, ?int $signal = null): ?int
            {
                $this->stopAttempted = true;

                $result = parent::stop($timeout, $signal);

                if ($this->cleanupFailure !== null) {
                    throw $this->cleanupFailure;
                }

                return $result;
            }
        };
        $siblingProcess = new class extends FakeInvokedProcess {
            public bool $stopAttempted = false;

            public function __construct()
            {
                parent::__construct('second', (new FakeProcessDescription)->runsFor(iterations: 10));
            }

            public function stop(float $timeout = 10, ?int $signal = null): ?int
            {
                $this->stopAttempted = true;

                return parent::stop($timeout, $signal);
            }
        };
        $pool = new InvokedProcessPool([$failingProcess, $siblingProcess]);

        try {
            $pool->stop(0);

            $this->fail('The running check failure was not thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cleanupFailure ?? $runningFailure, $exception);
        }

        $this->assertTrue($failingProcess->stopAttempted);
        $this->assertTrue($siblingProcess->stopAttempted);
        $this->assertFalse($siblingProcess->running());
    }

    public function testProcessPoolCanReceiveOutputForEachProcessViaStartMethod(): void
    {
        $factory = new Factory;

        $output = [];

        $pool = $factory->pool(function (Pool $pool): array {
            return [
                $pool->path(__DIR__)->command('ls'),
                $pool->path(__DIR__)->command('ls'),
            ];
        })->start(function (string $type, string $buffer, int|string $key) use (&$output): void {
            $output[$key][$type][] = $buffer;
        });

        $poolResults = $pool->wait();

        $this->assertNotSame([], $output[0]['out']);
        $this->assertNotSame([], $output[1]['out']);
        $this->assertInstanceOf(ProcessResult::class, $poolResults[0]);
        $this->assertInstanceOf(ProcessResult::class, $poolResults[1]);
        $this->assertStringContainsString('ProcessTest.php', $poolResults[0]->output());
        $this->assertStringContainsString('ProcessTest.php', $poolResults[1]->output());
    }

    public function testInvokedProcessPoolCanBeIterated(): void
    {
        $factory = new Factory;

        $pool = $factory->pool(function (Pool $pool): array {
            return [
                $pool->as('first')->path(__DIR__)->command('ls'),
                $pool->as('second')->path(__DIR__)->command('ls'),
            ];
        })->start();

        $keys = [];

        foreach ($pool as $key => $process) {
            $keys[] = $key;
        }

        $pool->wait();

        $this->assertSame(['first', 'second'], $keys);
    }

    public function testProcessPoolResultsCanBeIterated(): void
    {
        $factory = new Factory;

        $results = $factory->pool(function (Pool $pool): array {
            return [
                $pool->as('first')->path(__DIR__)->command('ls'),
                $pool->as('second')->path(__DIR__)->command('ls'),
            ];
        })->wait();

        $iterated = [];

        foreach ($results as $key => $result) {
            $iterated[$key] = $result->successful();
        }

        $this->assertSame(['first' => true, 'second' => true], $iterated);
    }

    public function testProcessPoolResultsCanBeEvaluatedByName(): void
    {
        $factory = new Factory;

        $pool = $factory->pool(function (Pool $pool): array {
            return [
                $pool->as('first')->path(__DIR__)->command('ls'),
                $pool->as('second')->path(__DIR__)->command('ls'),
            ];
        })->wait();

        $this->assertTrue($pool['first']->successful());
        $this->assertTrue($pool['second']->successful());

        $this->assertStringContainsString('ProcessTest.php', $pool['first']->output());
        $this->assertStringContainsString('ProcessTest.php', $pool['second']->output());
    }

    public function testOutputCanBeRetrievedViaStartCallback(): void
    {
        $factory = new Factory;

        $output = [];

        $process = $factory->path(__DIR__)->start('ls', function (string $type, string $buffer) use (&$output): void {
            $output[] = $buffer;
        });

        $process->wait();

        $this->assertStringContainsString('ProcessTest.php', implode('', $output));
    }

    public function testOutputCanBeRetrievedViaWaitCallback(): void
    {
        $factory = new Factory;

        $output = [];

        $process = $factory->path(__DIR__)->start('ls');

        $process->wait(function (string $type, string $buffer) use (&$output): void {
            $output[] = $buffer;
        });

        $this->assertStringContainsString('ProcessTest.php', implode('', $output));
    }

    public function testSynchronousOutputCallbackFailureStopsTheExactProcess(): void
    {
        $factory = new Factory;
        $failure = new RuntimeException('Output callback failed.');
        $processId = null;
        $callbackInvocations = 0;
        $command = <<<'SH'
        printf '%s\n' "$$"; trap 'printf "stopping\n"; exit 0' TERM; while :; do sleep 1; done
        SH;

        try {
            $factory->forever()->run($command, function (string $type, string $buffer) use (&$processId, &$callbackInvocations, $failure): void {
                ++$callbackInvocations;

                if (preg_match('/\d+/', $buffer, $matches) === 1) {
                    $processId = (int) $matches[0];
                }

                throw $failure;
            });

            $this->fail('The output callback failure was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertNotNull($processId);
            $this->assertFalse($this->processIsRunning($processId));
        } finally {
            $this->reapProcess($processId);
        }

        $this->assertSame(1, $callbackInvocations);
    }

    public function testInvokedProcessWaitCallbackFailureStopsTheExactProcess(): void
    {
        $factory = new Factory;
        $failure = new RuntimeException('Wait callback failed.');
        $processId = null;
        $caughtException = null;
        $nativeProcessWasRunning = null;
        $invokedProcessWasRunning = null;
        $command = <<<'SH'
        trap 'exit 0' TERM; while :; do printf '%s\n' "$$"; done
        SH;
        $process = $factory->timeout(5)->start($command);

        try {
            $process->wait(static function (string $type, string $buffer) use (&$processId, $failure): void {
                if (preg_match('/\d+/', $buffer, $matches) === 1) {
                    $processId = (int) $matches[0];
                }

                throw $failure;
            });
        } catch (RuntimeException $exception) {
            $caughtException = $exception;
            $nativeProcessWasRunning = $processId !== null && $this->processIsRunning($processId);
            $invokedProcessWasRunning = $process->running();
        } finally {
            $this->reapProcess($processId, $process);
        }

        $this->assertSame($failure, $caughtException);
        $this->assertNotNull($processId);
        $this->assertFalse($nativeProcessWasRunning);
        $this->assertFalse($invokedProcessWasRunning);
    }

    public function testRealInvokedProcessWaitUntilWithoutCallbackWaitsForCompletion(): void
    {
        $process = (new Factory)->start("printf 'done\\n'");

        $result = $process->waitUntil();

        $this->assertTrue($result->successful());
        $this->assertSame("done\n", $result->output());
        $this->assertFalse($process->running());
    }

    public function testInvokedProcessSupportsMacros(): void
    {
        InvokedProcess::macro('summary', function (): string {
            return 'Running: ' . $this->command();
        });
        $process = new InvokedProcess(SymfonyProcess::fromShellCommandline('echo hello'));

        $this->assertSame('Running: echo hello', $process->summary());
    }

    public function testRealInvokedProcessCanBeStoppedThroughContract(): void
    {
        $factory = new Factory;
        $process = $factory->start('sleep 60');
        $processId = $process->id();

        try {
            $process->ensureNotTimedOut();
            $this->assertNotNull($processId);

            $this->stopProcess($process);

            $this->assertFalse($process->running());
            $this->assertNull($process->id());
        } finally {
            $this->reapProcess($processId, $process);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    #[TestWith([true, true], 'wrapped operation cancellation')]
    #[TestWith([false, true], 'wrapped cleanup cancellation')]
    public function testStopStillTerminatesTheProcessWhenDatabaseReleaseFails(bool $releaseIsCanceled, bool $wrapped = false): void
    {
        $failure = $releaseIsCanceled
            ? new CanceledException('Database release canceled.')
            : new RuntimeException('Database release failed.');
        $cleanupFailure = $releaseIsCanceled
            ? new RuntimeException('Cleanup failed.')
            : new CanceledException('Cleanup canceled.');
        if ($wrapped) {
            if ($releaseIsCanceled) {
                $failure = new RuntimeException('Release cleanup failed.', previous: $failure);
            } else {
                $cleanupFailure = new RuntimeException('Stop cleanup failed.', previous: $cleanupFailure);
            }
        }
        $lease = Double::for(ConnectionLease::class)->strict();
        $lease->expects('releaseIfIdle')->throws($failure);
        $leaseState = new ConnectionLeaseState;
        $leaseState->leases['process'] = $lease;
        CoroutineContext::set(ConnectionLeaseState::CONTEXT_KEY, $leaseState);
        $process = Double::for(ProcessWithoutDestructor::class)->strict();
        $process->expects('isRunning')->returns(true);
        $process->expects('stop')->with(0.0, 15)->throws($cleanupFailure);
        $caught = null;

        try {
            (new InvokedProcess($process))->stop(5, 15);
        } catch (Throwable $exception) {
            $caught = $exception;
        } finally {
            CoroutineContext::forget(ConnectionLeaseState::CONTEXT_KEY);
        }

        $this->assertSame($releaseIsCanceled ? $failure : $cleanupFailure, $caught);
    }

    #[TestWith([0.0])]
    #[TestWith([10.0])]
    public function testInterruptedStopFinishesEmergencyCleanup(float $timeout): void
    {
        $cancellation = new CanceledException('Stop canceled.');
        $process = Double::for(ProcessWithoutDestructor::class)->strict();
        if ($timeout > 0) {
            $process->expects('isRunning')->returns(true);
        }
        $timeouts = [];
        $process->expects('stop')->with(Argument::type('float'), 15)->times(2)
            ->resolves(static function (float $stopTimeout) use (&$timeouts, $cancellation): int {
                $timeouts[] = $stopTimeout;

                return count($timeouts) === 1 ? throw $cancellation : 0;
            });
        $caught = null;

        try {
            (new InvokedProcess($process))->stop($timeout, 15);
        } catch (CanceledException $exception) {
            $caught = $exception;
        }

        $this->assertSame($cancellation, $caught);
        $this->assertSame([$timeout, 0.0], $timeouts);
    }

    #[TestWith(['run'])]
    #[TestWith(['start'])]
    #[TestWith(['start', true], 'wrapped cleanup cancellation')]
    public function testPendingProcessStopsTheChildWhenExecutionFailsBeforeHandoff(string $method, bool $cleanupIsCanceled = false): void
    {
        $failure = $method === 'run'
            ? new CanceledException('Run canceled.')
            : new RuntimeException('Input iterator failed.');
        $process = Double::for(ProcessWithoutDestructor::class)->strict();
        $process->expects('getCommandline')->returns('test-command');
        $process->expects($method)->with(null)->throws($failure);
        $cleanupFailure = $cleanupIsCanceled
            ? new RuntimeException('Stop cleanup failed.', previous: new CanceledException)
            : null;
        if ($cleanupFailure !== null) {
            $process->expects('stop')->times(2)->with(0.0, null)->throws($cleanupFailure);
        } else {
            $process->expects('stop')->with(0.0, null)->returns(0);
        }
        $pending = new class(new Factory, $process) extends PendingProcess {
            /**
             * Create a pending process with a controlled execution failure.
             */
            public function __construct(Factory $factory, private SymfonyProcess $process)
            {
                parent::__construct($factory);
            }

            /**
             * Return the controlled process.
             */
            protected function toSymfonyProcess(array|string|null $command): SymfonyProcess
            {
                return $this->process;
            }
        };
        $caught = null;

        try {
            $pending->{$method}('test-command');
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($cleanupFailure ?? $failure, $caught);
    }

    #[TestWith([false], 'ordinary callback failure')]
    #[TestWith([true], 'callback failure wraps cancellation')]
    #[TestWith([false, true], 'stop failure wraps cancellation')]
    public function testOutputGuardPreservesCancellationDuringEmergencyStop(bool $wrapped, bool $stopWrapped = false): void
    {
        $failure = new RuntimeException(
            'Output callback failed.',
            previous: $wrapped ? new CanceledException('Output canceled.') : null,
        );
        $cancellation = $stopWrapped
            ? new RuntimeException('Emergency stop failed.', previous: new CanceledException('Emergency stop canceled.'))
            : new CanceledException('Emergency stop canceled.');
        $process = Double::for(ProcessWithoutDestructor::class)->strict();
        $stops = 0;
        $process->expects('stop')->with(0.0)->times(2)
            ->resolves(static function () use (&$stops, $cancellation): int {
                return ++$stops === 1 ? throw $cancellation : 0;
            });
        $guard = new class {
            use GuardsProcessOutput {
                guardProcessOutput as public;
            }
        };
        $callback = $guard->guardProcessOutput($process, static function () use ($failure): never {
            throw $failure;
        });
        $caught = null;

        try {
            $callback(SymfonyProcess::OUT, 'output');
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($wrapped ? $failure : $cancellation, $caught);
    }

    public function testBasicProcessFake(): void
    {
        $factory = new Factory;
        $factory->fake();

        $result = $factory->run('ls -la');

        $this->assertSame('', $result->output());
        $this->assertSame('', $result->errorOutput());
        $this->assertEquals(0, $result->exitCode());
        $this->assertTrue($result->successful());
    }

    public function testBasicProcessFakeWithMultiLineCommand(): void
    {
        $factory = new Factory;

        $factory->preventStrayProcesses();

        $factory->fake([
            '*' => $expectedOutput = 'The output',
        ]);

        $result = $factory->run(<<<'COMMAND'
        git clone --depth 1 \
              --single-branch \
              --branch main \
              git://some-url .
        COMMAND);

        $this->assertSame(0, $result->exitCode());
        $this->assertSame("{$expectedOutput}\n", $result->output());
    }

    public function testProcessFakeWithMultiLineCommand(): void
    {
        $factory = new Factory;

        $factory->preventStrayProcesses();

        $factory->fake([
            '*--branch main*' => 'not this one',
            '*--branch develop*' => $expectedOutput = 'yes thank you',
        ]);

        $result = $factory->run(<<<'COMMAND'
        git clone --depth 1 \
              --single-branch \
              --branch develop \
              git://some-url .
        COMMAND);

        $this->assertSame(0, $result->exitCode());
        $this->assertSame("{$expectedOutput}\n", $result->output());
    }

    public function testProcessFakeExitCodes(): void
    {
        $factory = new Factory;
        $factory->fake(fn () => $factory->result('test output', exitCode: 1));

        $result = $factory->run('ls -la');
        $this->assertFalse($result->successful());
    }

    public function testProcessFakeExitCodeShorthand(): void
    {
        $factory = new Factory;
        $factory->fake(['ls -la' => 1]);

        $result = $factory->run('ls -la');

        $this->assertSame(1, $result->exitCode());
        $this->assertFalse($result->successful());
    }

    public function testProcessFakeExitCodeShorthandWhenStartingProcesses(): void
    {
        $factory = new Factory;
        $factory->fake(['ls -la' => 1]);

        $result = $factory->start('ls -la')->wait();
        $this->assertSame(1, $result->exitCode());
        $this->assertFalse($result->successful());
    }

    public function testBasicProcessFakeWithCustomOutput(): void
    {
        $factory = new Factory;
        $factory->fake(fn () => $factory->result('test output'));

        $result = $factory->run('ls -la');
        $this->assertSame("test output\n", $result->output());

        // Array of output...
        $factory = new Factory;
        $factory->fake(fn () => $factory->result(['line 1', 'line 2']));

        $result = $factory->run('ls -la');
        $this->assertSame("line 1\nline 2\n", $result->output());

        // Array of output with empty line...
        $factory = new Factory;
        $factory->fake(fn () => $factory->result(['line 1', '', 'line 2']));

        $result = $factory->run('ls -la');
        $this->assertSame("line 1\n\nline 2\n", $result->output());

        // Plain string...
        $factory = new Factory;
        $factory->fake(fn () => 'test output');

        $result = $factory->run('ls -la');
        $this->assertSame("test output\n", $result->output());

        // Plain array...
        $factory = new Factory;
        $factory->fake(fn () => ['line 1', 'line 2']);

        $result = $factory->run('ls -la');
        $this->assertSame("line 1\nline 2\n", $result->output());

        // Plain array with empty line...
        $factory = new Factory;
        $factory->fake(fn () => ['line 1', '', 'line 2']);

        $result = $factory->run('ls -la');
        $this->assertSame("line 1\n\nline 2\n", $result->output());

        // Process description...
        $factory = new Factory;
        $factory->fake(fn () => $factory->describe()->output('line 1')->output('line 2'));

        $result = $factory->run('ls -la');
        $this->assertSame("line 1\nline 2\n", $result->output());

        // Process description with empty line...
        $factory = new Factory;
        $factory->fake(fn () => $factory->describe()->output('line 1')->output('')->output('line 2'));

        $result = $factory->run('ls -la');
        $this->assertSame("line 1\n\nline 2\n", $result->output());
    }

    public function testProcessFakePreservesZeroCommandAndOutput(): void
    {
        $factory = new Factory;
        $factory->fake(fn () => '0');

        $result = $factory->run('0');

        $this->assertSame("0\n", $result->output());
        $factory->assertRan(fn ($process): bool => $process->command === '0');

        $process = $factory->start('0');

        $this->assertSame('0', $process->command());
        $this->assertSame("0\n", $process->wait()->output());
    }

    public function testProcessFakeWithErrorOutput(): void
    {
        $factory = new Factory;
        $factory->fake(fn () => $factory->result('standard output', 'error output'));

        $result = $factory->run('ls -la');
        $this->assertSame("standard output\n", $result->output());
        $this->assertSame("error output\n", $result->errorOutput());

        // Array of error output...
        $factory = new Factory;
        $factory->fake(fn () => $factory->result('standard output', ['line 1', 'line 2']));

        $result = $factory->run('ls -la');
        $this->assertSame("standard output\n", $result->output());
        $this->assertSame("line 1\nline 2\n", $result->errorOutput());

        // Using process description...
        $factory = new Factory;
        $factory->fake(fn () => $factory->describe()->output('standard output')->errorOutput('error output'));

        $result = $factory->run('ls -la');
        $this->assertSame("standard output\n", $result->output());
        $this->assertSame("error output\n", $result->errorOutput());
    }

    public function testCustomizedFakesPerCommand(): void
    {
        $factory = new Factory;

        $factory->fake([
            'ls *' => 'ls command',
            'cat *' => 'cat command',
        ]);

        $result = $factory->run('ls -la');
        $this->assertSame("ls command\n", $result->output());

        $result = $factory->run('cat composer.json');
        $this->assertSame("cat command\n", $result->output());
    }

    public function testProcessFakeSequences(): void
    {
        $factory = new Factory;

        $factory->fake([
            'ls *' => $factory->sequence()
                ->push('ls command 1')
                ->push('ls command 2'),
            'cat *' => 'cat command',
        ]);

        $result = $factory->run('ls -la');
        $this->assertSame("ls command 1\n", $result->output());

        $result = $factory->run('ls -la');
        $this->assertSame("ls command 2\n", $result->output());

        $result = $factory->run('cat composer.json');
        $this->assertSame("cat command\n", $result->output());
    }

    public function testProcessFakeSequenceNormalizesSeededResults(): void
    {
        $factory = new Factory;
        $factory->fake([
            'echo *' => $factory->sequence(['first', ['second', 'third']]),
        ]);

        $this->assertSame("first\n", $factory->run('echo value')->output());
        $this->assertSame("second\nthird\n", $factory->run('echo value')->output());
    }

    public function testProcessFakeSequencesCanReturnEmptyResultsWhenSequenceIsEmpty(): void
    {
        $factory = new Factory;

        $factory->fake([
            'ls *' => $factory->sequence()
                ->push('ls command 1')
                ->push('ls command 2')
                ->dontFailWhenEmpty(),
        ]);

        $result = $factory->run('ls -la');
        $this->assertSame("ls command 1\n", $result->output());

        $result = $factory->run('ls -la');
        $this->assertSame("ls command 2\n", $result->output());

        $result = $factory->run('ls -la');
        $this->assertSame('', $result->output());
    }

    public function testProcessFakeSequencesCanThrowWhenSequenceIsEmpty(): void
    {
        $this->expectException(OutOfBoundsException::class);

        $factory = new Factory;

        $factory->fake([
            'ls *' => $factory->sequence()
                ->push('ls command 1')
                ->push('ls command 2'),
        ]);

        $result = $factory->run('ls -la');
        $this->assertSame("ls command 1\n", $result->output());

        $result = $factory->run('ls -la');
        $this->assertSame("ls command 2\n", $result->output());

        $result = $factory->run('ls -la');
    }

    public function testStrayProcessesCanBePreventedWithStringCommand(): void
    {
        $this->expectExceptionObject(new RuntimeException('Attempted process [cat composer.json] without a matching fake.'));

        $factory = new Factory;

        $factory->preventStrayProcesses();

        $factory->fake([
            'ls *' => 'ls command',
        ]);

        $result = $factory->run('cat composer.json');
    }

    public function testStrayProcessesCanBePreventedWithArrayCommand(): void
    {
        $this->expectExceptionObject(new RuntimeException("Attempted process ['cat composer.json'] without a matching fake."));

        $factory = new Factory;

        $factory->preventStrayProcesses();

        $factory->fake([
            'ls *' => 'ls command',
        ]);

        $result = $factory->run(['cat composer.json']);
    }

    public function testStrayProcessesActuallyRunByDefault(): void
    {
        $factory = new Factory;

        $factory->fake([
            'cat *' => 'cat command',
        ]);

        $result = $factory->path(__DIR__)->run('ls');
        $this->assertStringContainsString('ProcessTest.php', $result->output());
    }

    public function testProcessFakeThrowShorthand(): void
    {
        $this->expectExceptionObject(new RuntimeException('fake exception message'));

        $factory = new Factory;

        $factory->fake(['cat me' => new RuntimeException('fake exception message')]);

        $factory->run('cat me');
    }

    public function testProcessFakeThrowShorthandWhenStartingProcesses(): void
    {
        $this->expectExceptionObject(new RuntimeException('fake exception message'));

        $factory = new Factory;

        $factory->fake(['cat me' => new RuntimeException('fake exception message')]);

        $factory->start('cat me');
    }

    public function testFakeSymfonyTimeoutsAreConvertedToFrameworkTimeouts(): void
    {
        $factory = new Factory;
        $timeout = new SymfonyTimeoutException(new SymfonyProcess(['unused'], timeout: 3), SymfonyTimeoutException::TYPE_GENERAL);
        $factory->fake(['unused' => $timeout]);

        try {
            $factory->run('unused');
            $this->fail('The fake timeout must be converted.');
        } catch (ProcessTimedOutException $exception) {
            $this->assertSame($timeout, $exception->getPrevious());
            $this->assertSame(3.0, $exception->exceededTimeout());
        }
    }

    public function testFakeProcessesCanThrow(): void
    {
        $this->expectException(ProcessFailedException::class);

        $factory = new Factory;

        $factory->fake(fn () => $factory->result(exitCode: 1));

        $result = $factory->path(__DIR__)->run('ls');
        $result->throw();
    }

    public function testFakeProcessesThrowIfTrue(): void
    {
        $this->expectException(ProcessFailedException::class);

        $factory = new Factory;

        $factory->fake(fn () => $factory->result(exitCode: 1));

        $result = $factory->path(__DIR__)->run('ls');
        $result->throwIf(true);
    }

    public function testFakeProcessesDontThrowIfFalse(): void
    {
        $factory = new Factory;

        $factory->fake(fn () => $factory->result(exitCode: 1));

        $result = $factory->path(__DIR__)->run('ls');
        $this->assertSame($result, $result->throwIf(false));
    }

    public function testRealProcessesCanHaveErrorOutput(): void
    {
        $factory = new Factory;
        $result = $factory->path(__DIR__)->run('echo "Hello World" >&2; exit 1;');

        $this->assertFalse($result->successful());
        $this->assertSame('', $result->output());
        $this->assertSame("Hello World\n", $result->errorOutput());
    }

    public function testQuietProcessesReturnEmptyOutput(): void
    {
        $factory = new Factory;
        $result = $factory->quietly()->path(__DIR__)->run('echo "Hello World"; echo "Hello World" >&2; exit 1;');

        $this->assertFalse($result->successful());
        $this->assertSame(1, $result->exitCode());
        $this->assertSame('', $result->output());
        $this->assertSame('', $result->errorOutput());
        $this->assertFalse($result->seeInOutput('Hello World'));
        $this->assertFalse($result->seeInErrorOutput('Hello World'));
    }

    public function testQuietProcessesCanThrow(): void
    {
        $factory = new Factory;
        $result = $factory->quietly()->path(__DIR__)->run('echo "Hello World" >&2; exit 1;');

        try {
            $result->throw();

            $this->fail('A ProcessFailedException was not thrown.');
        } catch (ProcessFailedException $e) {
            $this->assertSame(
                <<<'EOT'
                The command "echo "Hello World" >&2; exit 1;" failed.

                Exit Code: 1
                EOT,
                $e->getMessage()
            );

            $this->assertSame(1, $e->getCode());
            $this->assertSame($result, $e->result);
        }
    }

    public function testQuietProcessesInPoolsCanThrow(): void
    {
        $this->expectException(ProcessFailedException::class);

        $factory = new Factory;

        $results = $factory->concurrently(fn (Pool $pool): array => [
            $pool->quietly()->path(__DIR__)->command('exit 1;'),
        ]);

        $this->assertTrue($results->failed());

        $results[0]->throw();
    }

    public function testFakeProcessesCanThrowWithoutOutput(): void
    {
        $this->expectException(ProcessFailedException::class);
        $this->expectExceptionMessageIs(
            <<<'EOT'
            The command "exit 1;" failed.

            Exit Code: 1
            EOT
        );

        $factory = new Factory;
        $factory->fake(fn () => $factory->result(exitCode: 1));
        $result = $factory->path(__DIR__)->run('exit 1;');

        $result->throw();
    }

    public function testRealProcessesCanThrowWithoutOutput(): void
    {
        $this->expectException(ProcessFailedException::class);
        $this->expectExceptionMessageIs(
            <<<'EOT'
            The command "exit 1;" failed.

            Exit Code: 1
            EOT
        );

        $factory = new Factory;
        $result = $factory->path(__DIR__)->run('exit 1;');

        $result->throw();
    }

    public function testFakeProcessesCanThrowWithErrorOutput(): void
    {
        $this->expectException(ProcessFailedException::class);
        $this->expectExceptionMessageIsOrContains(
            <<<'EOT'
            The command "echo "Hello World" >&2; exit 1;" failed.

            Exit Code: 1

            Error Output:
            ================
            Hello World
            EOT
        );

        $factory = new Factory;
        $factory->fake(fn () => $factory->result(errorOutput: 'Hello World', exitCode: 1));
        $result = $factory->path(__DIR__)->run('echo "Hello World" >&2; exit 1;');

        $result->throw();
    }

    public function testRealProcessesCanThrowWithErrorOutput(): void
    {
        $this->expectException(ProcessFailedException::class);
        $this->expectExceptionMessageIsOrContains(
            <<<'EOT'
            The command "echo "Hello World" >&2; exit 1;" failed.

            Exit Code: 1

            Error Output:
            ================
            Hello World
            EOT
        );

        $factory = new Factory;
        $result = $factory->path(__DIR__)->run('echo "Hello World" >&2; exit 1;');

        $result->throw();
    }

    public function testFakeProcessesCanThrowWithOutput(): void
    {
        $this->expectException(ProcessFailedException::class);
        $this->expectExceptionMessageIsOrContains(
            <<<'EOT'
            The command "echo "Hello World" >&1; exit 1;" failed.

            Exit Code: 1

            Output:
            ================
            Hello World
            EOT
        );

        $factory = new Factory;
        $factory->fake(fn () => $factory->result(output: 'Hello World', exitCode: 1));
        $result = $factory->path(__DIR__)->run('echo "Hello World" >&1; exit 1;');

        $result->throw();
    }

    public function testRealProcessesCanThrowWithOutput(): void
    {
        $this->expectException(ProcessFailedException::class);
        $this->expectExceptionMessageIsOrContains(
            <<<'EOT'
            The command "echo "Hello World" >&1; exit 1;" failed.

            Exit Code: 1

            Output:
            ================
            Hello World
            EOT
        );

        $factory = new Factory;
        $result = $factory->path(__DIR__)->run('echo "Hello World" >&1; exit 1;');

        $result->throw();
    }

    public function testRealProcessesCanTimeout(): void
    {
        if (! env('RUN_BLOCKING_TESTS', false)) {
            $this->markTestSkipped('Skip blocking tests');
        }

        $this->expectException(ProcessTimedOutException::class);
        $this->expectExceptionMessageIs(
            'The process "sleep 2; exit 1;" exceeded the timeout of 1 seconds.'
        );

        $factory = new Factory;
        $result = $factory->timeout(1)->path(__DIR__)->run('sleep 2; exit 1;');

        $result->throw();
    }

    public function testATimeoutCanBeSetWithACarbonInterval(): void
    {
        if (! env('RUN_BLOCKING_TESTS', false)) {
            $this->markTestSkipped('Skip blocking tests');
        }

        $this->expectException(ProcessTimedOutException::class);
        $this->expectExceptionMessageIs(
            'The process "sleep 2; exit 1;" exceeded the timeout of 1 seconds.'
        );

        $factory = new Factory;
        $timeout = CarbonInterval::milliseconds(1_000);
        $result = $factory->timeout($timeout)->path(__DIR__)->run('sleep 2; exit 1;');

        $result->throw();
    }

    public function testASubSecondTimeoutCanBeSetWithACarbonInterval(): void
    {
        if (! env('RUN_BLOCKING_TESTS', false)) {
            $this->markTestSkipped('Skip blocking tests');
        }

        $factory = new Factory;

        try {
            $factory->timeout(CarbonInterval::milliseconds(500))->path(__DIR__)->run('sleep 2;');

            $this->fail('The process did not time out.');
        } catch (ProcessTimedOutException $e) {
            $this->assertSame(0.5, $e->exceededTimeout());
        }
    }

    public function testASubSecondIdleTimeoutCanBeSetWithACarbonInterval(): void
    {
        if (! env('RUN_BLOCKING_TESTS', false)) {
            $this->markTestSkipped('Skip blocking tests');
        }

        $factory = new Factory;

        try {
            $factory->idleTimeout(CarbonInterval::milliseconds(500))->path(__DIR__)->run('sleep 2;');

            $this->fail('The process did not time out.');
        } catch (ProcessIdleTimedOutException $e) {
            $this->assertSame(0.5, $e->exceededTimeout());
        }
    }

    public function testGeneralTimeoutsThrowTheBaseException(): void
    {
        if (! env('RUN_BLOCKING_TESTS', false)) {
            $this->markTestSkipped('Skip blocking tests');
        }

        $factory = new Factory;

        try {
            $factory->timeout(1)->path(__DIR__)->run('sleep 2;');

            $this->fail('The process did not time out.');
        } catch (ProcessTimedOutException $e) {
            $this->assertNotInstanceOf(ProcessIdleTimedOutException::class, $e);
            $this->assertSame(1.0, $e->exceededTimeout());
        }
    }

    public function testIdleTimeoutsThrowTheIdleException(): void
    {
        if (! env('RUN_BLOCKING_TESTS', false)) {
            $this->markTestSkipped('Skip blocking tests');
        }

        $factory = new Factory;

        try {
            $factory->timeout(10)->idleTimeout(1)->path(__DIR__)->run('sleep 5;');

            $this->fail('The process did not time out.');
        } catch (ProcessIdleTimedOutException $e) {
            $this->assertSame(1.0, $e->exceededTimeout());
        }
    }

    public function testIdleTimeoutsAreStillCaughtByTheBaseException(): void
    {
        if (! env('RUN_BLOCKING_TESTS', false)) {
            $this->markTestSkipped('Skip blocking tests');
        }

        $this->expectException(ProcessTimedOutException::class);

        $factory = new Factory;
        $factory->timeout(10)->idleTimeout(1)->path(__DIR__)->run('sleep 5;');
    }

    public function testTimedOutProcessesStillExposeTheirResult(): void
    {
        if (! env('RUN_BLOCKING_TESTS', false)) {
            $this->markTestSkipped('Skip blocking tests');
        }

        $factory = new Factory;

        try {
            $factory->timeout(1)->path(__DIR__)->run('echo "Hello World"; sleep 2;');

            $this->fail('The process did not time out.');
        } catch (ProcessTimedOutException $e) {
            $this->assertStringContainsString('Hello World', $e->result->output());
        }
    }

    public function testRealProcessesCanThrowIfTrue(): void
    {
        $this->expectException(ProcessFailedException::class);

        $factory = new Factory;
        $result = $factory->path(__DIR__)->run('echo "Hello World" >&2; exit 1;');

        $result->throwIf(true);
    }

    public function testRealProcessesDoesntThrowIfFalse(): void
    {
        $factory = new Factory;
        $result = $factory->path(__DIR__)->run('echo "Hello World" >&2; exit 1;');

        $this->assertSame($result, $result->throwIf(false));
    }

    public function testRealProcessesCanUseStandardInput(): void
    {
        $factory = new Factory;
        $result = $factory->input('foobar')->run('cat');

        $this->assertSame('foobar', $result->output());
    }

    public function testRealProcessesCanInheritStandardStreams(): void
    {
        $factory = new Factory;
        $result = $factory->inheritStdio()->run('exit 3');

        $this->assertSame(3, $result->exitCode());
        $this->assertSame('', $result->output());
        $this->assertSame('', $result->errorOutput());

        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $script = <<<'PHP'
            require $argv[1];
            $command = [
                PHP_BINARY,
                '-r',
                '$input = stream_get_contents(STDIN); fwrite(STDOUT, "out:" . $input); fwrite(STDERR, "err:" . $input); exit(3);',
            ];
            $pending = (new \Hypervel\Process\Factory)->timeout(10)->inheritStdio();
            $result = $argv[2] === 'start'
                ? $pending->start($command)->wait()
                : $pending->run($command);
            if ($result->output() !== '' || $result->errorOutput() !== '') {
                fwrite(STDERR, 'unexpected-captured-output');
                exit(99);
            }
            exit($result->exitCode());
            PHP;

        foreach (['run', 'start'] as $mode) {
            $roundTrip = $factory->timeout(10)
                ->input('ping-' . $mode)
                ->run([PHP_BINARY, '-r', $script, $autoload, $mode]);

            $this->assertSame(3, $roundTrip->exitCode());
            $this->assertSame('out:ping-' . $mode, $roundTrip->output());
            $this->assertSame('err:ping-' . $mode, $roundTrip->errorOutput());
        }
    }

    public function testProcessesInheritingStandardStreamsCanBeFaked(): void
    {
        $factory = new Factory;
        $factory->fake(['ls *' => 'ls command']);

        $result = $factory->inheritStdio()->run('ls -la');

        $this->assertSame("ls command\n", $result->output());
        $factory->assertRan(fn (PendingProcess $process) => $process->inheritStdio);
    }

    public function testAsynchronousProcessesInheritingStandardStreamsCanBeFaked(): void
    {
        $factory = new Factory;
        $factory->fake(['ls *' => 'ls command']);

        $result = $factory->inheritStdio()->start('ls -la')->wait();

        $this->assertSame("ls command\n", $result->output());
        $factory->assertRan(fn (PendingProcess $process) => $process->inheritStdio);
    }

    public function testRealProcessesPreserveZeroStandardInput(): void
    {
        $result = (new Factory)->input('0')->run('cat');

        $this->assertSame('0', $result->output());
    }

    public function testChildStandardInputReadAllowsOtherCoroutinesToRun(): void
    {
        // Swoole's hooked proc_open gives the child socket-backed standard input.
        $input = new InputStream;
        $input->write('Test ');
        $output = '';
        $process = null;

        try {
            $process = (new Factory)->input($input)->timeout(5)->start(
                [PHP_BINARY, __DIR__ . '/Fixtures/read-stdin-in-coroutine.php'],
                static function (string $type, string $buffer) use ($input, &$output): void {
                    if ($type === 'out') {
                        $output .= $buffer;
                    }

                    if (! $input->isClosed() && str_contains($output, "ready\n")) {
                        $input->write("message\n");
                        $input->close();
                    }
                },
            );

            $result = $process->wait();

            $this->assertTrue($result->successful(), $result->errorOutput());
            $this->assertSame("ready\nTest message\n", $result->output());
        } finally {
            $input->close();
            $process?->stop(0);
        }
    }

    public function testProcessPipe(): void
    {
        $factory = new Factory;
        $factory->fake([
            'cat *' => "Hello, world\nfoo\nbar",
        ]);

        $pipe = $factory->pipe(function ($pipe) {
            $pipe->command('cat test');
            $pipe->command('grep -i "foo"');
        });

        $this->assertSame("foo\n", $pipe->output());
    }

    public function testProcessPipeFailed(): void
    {
        $factory = new Factory;
        $factory->fake([
            'cat *' => $factory->result(exitCode: 1),
        ]);

        $pipe = $factory->pipe(function ($pipe) {
            $pipe->command('cat test');
            $pipe->command('grep -i "foo"');
        });

        $this->assertTrue($pipe->failed());
    }

    public function testProcessSimplePipe(): void
    {
        $factory = new Factory;
        $factory->fake([
            'cat *' => "Hello, world\nfoo\nbar",
        ]);

        $pipe = $factory->pipe([
            'cat test',
            'grep -i "foo"',
        ]);

        $this->assertSame("foo\n", $pipe->output());
    }

    public function testProcessSimplePipeFailed(): void
    {
        $factory = new Factory;
        $factory->fake([
            'cat *' => $factory->result(exitCode: 1),
        ]);

        $pipe = $factory->pipe([
            'cat test',
            'grep -i "foo"',
        ]);

        $this->assertTrue($pipe->failed());
    }

    public function testEmptyCallbackPipeFailsDescriptively(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Process pipe must contain at least one pending process.');

        (new Factory)->pipe(static function (): void {
        });
    }

    public function testEmptyArrayPipeFailsDescriptively(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Process pipe must contain at least one pending process.');

        (new Factory)->pipe([]);
    }

    public function testFakeInvokedProcessOutputWithLatestOutput(): void
    {
        $factory = new Factory;

        $factory->fake(function () use ($factory) {
            return $factory->describe()
                ->output('ONE')
                ->output('TWO')
                ->output('THREE')
                ->runsFor(iterations: 3);
        });

        $process = $factory->start('echo "ONE"; sleep 1; echo "TWO"; sleep 1; echo "THREE"; sleep 1;');

        $latestOutput = [];
        $output = [];

        while ($process->running()) {
            $latestOutput[] = $process->latestOutput();
            $output[] = $process->output();
        }

        $this->assertSame("ONE\n", $latestOutput[0]);
        $this->assertSame("ONE\nTWO\n", $output[0]);

        $this->assertSame("THREE\n", $latestOutput[1]);
        $this->assertSame("ONE\nTWO\nTHREE\n", $output[1]);

        $this->assertSame('', $latestOutput[2]);
        $this->assertSame("ONE\nTWO\nTHREE\n", $output[2]);
    }

    public function testFakeInvokedProcessWaitUntil(): void
    {
        $factory = new Factory;

        $factory->fake(function () use ($factory) {
            return $factory->describe()
                ->output('WAITING')
                ->output('READY')
                ->output('DONE')
                ->runsFor(iterations: 3);
        });

        $process = $factory->start('echo "WAITING"; sleep 1; echo "READY"; sleep 1; echo "DONE";');

        $callbackInvoked = [];

        $result = $process->waitUntil(function ($type, $buffer) use (&$callbackInvoked) {
            $callbackInvoked[] = $buffer;

            return str_contains($buffer, 'READY');
        });

        $this->assertInstanceOf(ProcessResult::class, $result);
        $this->assertTrue($result->successful());
        $this->assertContains("WAITING\n", $callbackInvoked);
        $this->assertContains("READY\n", $callbackInvoked);
    }

    public function testFakeInvokedProcessWaitUntilLeavesProcessRunningAndRestoresOutputHandler(): void
    {
        $factory = new Factory;
        $factory->fake(fn () => $factory->describe()
            ->output('WAITING')
            ->output('READY')
            ->output('DONE')
            ->runsFor(iterations: 5));
        $generalOutput = [];
        $process = $factory->start('long-running-command', function (string $type, string $buffer) use (&$generalOutput): void {
            $generalOutput[] = $buffer;
        });

        $process->waitUntil(static fn (string $type, string $buffer): bool => str_contains($buffer, 'READY'));

        $this->assertNotNull($process->id());
        $this->assertTrue($process->running());
        $this->assertSame(["DONE\n"], $generalOutput);

        $process->stop(0);
    }

    public function testFakeInvokedProcessReturnsEmptyOutputWhenNothingWasProduced(): void
    {
        $factory = new Factory;
        $factory->fake(fn () => $factory->describe()->runsFor(iterations: 1));
        $process = $factory->start('silent-command');

        $this->assertSame('', $process->output());
        $this->assertSame('', $process->errorOutput());

        $process->stop(0);
    }

    public function testFakeInvokedProcessCallbackFailureIsTerminalAcrossEntryPoints(): void
    {
        $factory = new Factory;
        $factory->fake(fn () => $factory->describe()
            ->output('OUTPUT')
            ->runsFor(iterations: 3));
        $runningFailure = new RuntimeException('Running callback failed.');
        $runningInvocations = 0;
        $runningProcess = $factory->start('running-command', function () use ($runningFailure, &$runningInvocations): void {
            ++$runningInvocations;

            throw $runningFailure;
        });

        try {
            $runningProcess->running();

            $this->fail('The running callback failure was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($runningFailure, $exception);
        }

        $this->assertFalse($runningProcess->running());
        $this->assertNull($runningProcess->id());
        $this->assertSame(1, $runningInvocations);

        $waitFailure = new RuntimeException('Wait callback failed.');
        $waitInvocations = 0;
        $waitProcess = $factory->start('wait-command');

        try {
            $waitProcess->wait(function () use ($waitFailure, &$waitInvocations): void {
                ++$waitInvocations;

                throw $waitFailure;
            });

            $this->fail('The wait callback failure was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($waitFailure, $exception);
        }

        $this->assertFalse($waitProcess->running());
        $this->assertNull($waitProcess->id());
        $this->assertSame(1, $waitInvocations);
    }

    public function testFakeInvokedProcessNormalizesCallableOutputHandlers(): void
    {
        $factory = new Factory;
        $factory->fake(fn () => $factory->describe()
            ->output('OUTPUT')
            ->runsFor(iterations: 2));
        $handler = new class {
            /** @var list<array{string, string}> */
            public array $received = [];

            public function __invoke(string $type, string $buffer): void
            {
                $this->received[] = [$type, $buffer];
            }
        };
        $runningProcess = $factory->start('running-command', $handler);

        $this->assertTrue($runningProcess->running());
        $runningProcess->stop(0);

        $waitProcess = $factory->start('wait-command');
        $waitProcess->wait($handler);

        $this->assertSame([
            ['out', "OUTPUT\n"],
            ['out', "OUTPUT\n"],
        ], $handler->received);
    }

    public function testFakeInvokedProcessWaitUntilWithNoCallback(): void
    {
        $factory = new Factory;

        $factory->fake(function () use ($factory) {
            return $factory->describe()
                ->output('OUTPUT');
        });

        $process = $factory->start('echo "OUTPUT"');

        $result = $process->waitUntil();

        $this->assertInstanceOf(ProcessResult::class, $result);
        $this->assertTrue($result->successful());
        $this->assertSame("OUTPUT\n", $result->output());
    }

    public function testFakeInvokedProcessWaitUntilWithErrorOutput(): void
    {
        $factory = new Factory;

        $factory->fake(function () use ($factory) {
            return $factory->describe()
                ->output('STDOUT')
                ->errorOutput('ERROR1')
                ->errorOutput('TARGET_ERROR')
                ->output('MORE_STDOUT')
                ->runsFor(iterations: 4);
        });

        $process = $factory->start('echo "STDOUT"; echo "ERROR1" >&2; echo "TARGET_ERROR" >&2; echo "MORE_STDOUT";');

        $callbackInvoked = [];

        $result = $process->waitUntil(function ($type, $buffer) use (&$callbackInvoked) {
            $callbackInvoked[] = [$type, $buffer];

            return str_contains($buffer, 'TARGET_ERROR');
        });

        $this->assertInstanceOf(ProcessResult::class, $result);
        $this->assertTrue($result->successful());
        $this->assertContains(['out', "STDOUT\n"], $callbackInvoked);
        $this->assertContains(['err', "ERROR1\n"], $callbackInvoked);
        $this->assertContains(['err', "TARGET_ERROR\n"], $callbackInvoked);
    }

    public function testFakeInvokedProcessWaitUntilCalledTwice(): void
    {
        $factory = new Factory;

        $factory->fake(function () use ($factory) {
            return $factory->describe()
                ->output('FIRST')
                ->output('SECOND')
                ->output('THIRD')
                ->output('FOURTH')
                ->runsFor(iterations: 4);
        });

        $process = $factory->start('echo "FIRST"; echo "SECOND"; echo "THIRD"; echo "FOURTH";');

        $firstCallbackInvoked = [];
        $secondCallbackInvoked = [];

        $firstResult = $process->waitUntil(function ($type, $buffer) use (&$firstCallbackInvoked) {
            $firstCallbackInvoked[] = $buffer;

            return str_contains($buffer, 'SECOND');
        });

        $this->assertInstanceOf(ProcessResult::class, $firstResult);
        $this->assertTrue($firstResult->successful());
        $this->assertContains("FIRST\n", $firstCallbackInvoked);
        $this->assertContains("SECOND\n", $firstCallbackInvoked);
        $this->assertCount(2, $firstCallbackInvoked);

        $secondResult = $process->waitUntil(function ($type, $buffer) use (&$secondCallbackInvoked) {
            $secondCallbackInvoked[] = $buffer;

            return str_contains($buffer, 'FOURTH');
        });

        $this->assertInstanceOf(ProcessResult::class, $secondResult);
        $this->assertTrue($secondResult->successful());
        $this->assertContains("THIRD\n", $secondCallbackInvoked);
        $this->assertContains("FOURTH\n", $secondCallbackInvoked);
        $this->assertCount(2, $secondCallbackInvoked);
    }

    public function testFakeInvokedProcessWaitUntilThatNeverMatches(): void
    {
        $factory = new Factory;

        $factory->fake(function () use ($factory) {
            return $factory->describe()
                ->output('LINE1')
                ->output('LINE2')
                ->output('LINE3')
                ->runsFor(iterations: 3);
        });

        $process = $factory->start('echo "LINE1"; echo "LINE2"; echo "LINE3";');

        $callbackInvoked = [];

        $result = $process->waitUntil(function ($type, $buffer) use (&$callbackInvoked) {
            $callbackInvoked[] = $buffer;

            return str_contains($buffer, 'NEVER_MATCHES');
        });

        $this->assertInstanceOf(ProcessResult::class, $result);
        $this->assertTrue($result->successful());
        $this->assertCount(3, $callbackInvoked);
        $this->assertContains("LINE1\n", $callbackInvoked);
        $this->assertContains("LINE2\n", $callbackInvoked);
        $this->assertContains("LINE3\n", $callbackInvoked);
    }

    public function testFakeInvokedProcessWaitUntilFollowedByWait(): void
    {
        $factory = new Factory;

        $factory->fake(function () use ($factory) {
            return $factory->describe()
                ->output('FIRST')
                ->output('SECOND')
                ->output('THIRD')
                ->runsFor(iterations: 3);
        });

        $process = $factory->start('echo "FIRST"; echo "SECOND"; echo "THIRD";');

        $waitUntilCallbacks = [];
        $waitCallbacks = [];

        $process->waitUntil(function ($type, $buffer) use (&$waitUntilCallbacks) {
            $waitUntilCallbacks[] = $buffer;

            return str_contains($buffer, 'FIRST');
        });

        $result = $process->wait(function ($type, $buffer) use (&$waitCallbacks) {
            $waitCallbacks[] = $buffer;
        });

        $this->assertInstanceOf(ProcessResult::class, $result);
        $this->assertTrue($result->successful());
        $this->assertCount(1, $waitUntilCallbacks);
        $this->assertSame("FIRST\n", $waitUntilCallbacks[0]);
        $this->assertCount(2, $waitCallbacks);
        $this->assertContains("SECOND\n", $waitCallbacks);
        $this->assertContains("THIRD\n", $waitCallbacks);
    }

    public function testFakeInvokedProcessWaitCalledTwice(): void
    {
        $factory = new Factory;

        $factory->fake(function () use ($factory) {
            return $factory->describe()
                ->output('FIRST')
                ->output('SECOND')
                ->output('THIRD')
                ->runsFor(iterations: 3);
        });

        $process = $factory->start('echo "FIRST"; echo "SECOND"; echo "THIRD";');

        $firstCallbackInvoked = [];
        $secondCallbackInvoked = [];

        $firstResult = $process->wait(function ($type, $buffer) use (&$firstCallbackInvoked) {
            $firstCallbackInvoked[] = $buffer;
        });

        $this->assertInstanceOf(ProcessResult::class, $firstResult);
        $this->assertTrue($firstResult->successful());
        $this->assertCount(3, $firstCallbackInvoked);
        $this->assertContains("FIRST\n", $firstCallbackInvoked);
        $this->assertContains("SECOND\n", $firstCallbackInvoked);
        $this->assertContains("THIRD\n", $firstCallbackInvoked);

        $secondResult = $process->wait(function ($type, $buffer) use (&$secondCallbackInvoked) {
            $secondCallbackInvoked[] = $buffer;
        });

        $this->assertInstanceOf(ProcessResult::class, $secondResult);
        $this->assertTrue($secondResult->successful());
        $this->assertEmpty($secondCallbackInvoked);
    }

    public function testFakeInvokedProcessWaitFollowedByWaitUntil(): void
    {
        $factory = new Factory;

        $factory->fake(function () use ($factory) {
            return $factory->describe()
                ->output('FIRST')
                ->output('SECOND')
                ->output('THIRD')
                ->runsFor(iterations: 3);
        });

        $process = $factory->start('echo "FIRST"; echo "SECOND"; echo "THIRD";');

        $waitCallbacks = [];
        $waitUntilCallbacks = [];

        $process->wait(function ($type, $buffer) use (&$waitCallbacks) {
            $waitCallbacks[] = $buffer;
        });

        $result = $process->waitUntil(function ($type, $buffer) use (&$waitUntilCallbacks) {
            $waitUntilCallbacks[] = $buffer;

            return str_contains($buffer, 'THIRD');
        });

        $this->assertInstanceOf(ProcessResult::class, $result);
        $this->assertTrue($result->successful());
        $this->assertCount(3, $waitCallbacks);
        $this->assertEmpty($waitUntilCallbacks);
    }

    public function testFakeInvokedProcessCanBeStopped(): void
    {
        $factory = new Factory;

        $factory->fake(function () use ($factory): FakeProcessDescription {
            return $factory->describe()
                ->output('STARTED')
                ->exitCode(143)
                ->runsFor(iterations: 10);
        });

        $process = $factory->start('sleep 100');

        $this->assertTrue($process->running());
        $this->assertNotNull($process->id());
        $this->assertSame(143, $process->stop());
        $this->assertFalse($process->running());
        $this->assertNull($process->id());
    }

    public function testFakeInvokedProcessStopsInvokingOutputHandlerOnceStopped(): void
    {
        $factory = new Factory;

        $factory->fake(function () use ($factory): FakeProcessDescription {
            return $factory->describe()
                ->output('FIRST')
                ->output('SECOND')
                ->output('THIRD')
                ->runsFor(iterations: 10);
        });

        $output = [];

        $process = $factory->start('sleep 100', function (string $type, string $buffer) use (&$output): void {
            $output[] = $buffer;
        });

        while ($process->running()) {
            $process->stop();
        }

        $process->id();
        $process->wait();

        $this->assertSame(["FIRST\n"], $output);
    }

    #[TestWith(['waitUntil'])]
    #[TestWith(['wait'])]
    public function testFakeInvokedProcessStopsInvokingOutputHandlerWhenStoppedFromWithinIt(string $method): void
    {
        $factory = new Factory;

        $factory->fake(function () use ($factory): FakeProcessDescription {
            return $factory->describe()
                ->output('FIRST')
                ->output('SECOND')
                ->output('THIRD')
                ->runsFor(iterations: 10);
        });

        $output = [];

        $process = $factory->start('sleep 100');

        $process->{$method}(function (string $type, string $buffer) use (&$output, $process): bool {
            $output[] = $buffer;

            $process->stop();

            return false;
        });

        $this->assertSame(["FIRST\n"], $output);
    }

    public function testFakeInvokedProcessPoolCanBeStopped(): void
    {
        $factory = new Factory;

        $factory->fake(function () use ($factory): FakeProcessDescription {
            return $factory->describe()->runsFor(iterations: 10);
        });

        $pool = $factory->pool(function (Pool $pool): array {
            return [
                $pool->command('sleep 100'),
                $pool->command('sleep 100'),
            ];
        })->start();

        $this->assertCount(2, $pool->running());
        $this->assertInstanceOf(Collection::class, $pool->stop());
        $this->assertCount(0, $pool->running());
    }

    public function testFakeInvokedProcessNeverTimesOut(): void
    {
        $factory = new Factory;

        $factory->fake(function () use ($factory): FakeProcessDescription {
            return $factory->describe()->runsFor(iterations: 10);
        });

        $process = $factory->timeout(1)->start('sleep 100');

        $this->assertNull($process->ensureNotTimedOut());
    }

    public function testBasicFakeAssertions(): void
    {
        $factory = new Factory;

        $factory->fake();

        $result = $factory->run('ls -la');

        $factory->assertRan(function (PendingProcess $process, ProcessResult $result): bool {
            return $process->command === 'ls -la';
        });

        $factory->assertRanTimes(function (PendingProcess $process, ProcessResult $result): bool {
            return $process->command === 'ls -la';
        }, 1);

        $factory->assertNotRan(function (PendingProcess $process, ProcessResult $result): bool {
            return $process->command === 'cat foo';
        });
    }

    public function testAssertRanWithFalsyCommandString(): void
    {
        $factory = new Factory;

        $factory->fake();

        $factory->run('0');

        $factory->assertRan('0');
        $factory->assertRanTimes('0', 1);
        $factory->assertNotRan('ls -la');
    }

    public function testAssertRanWithFalsyStartedCommandString(): void
    {
        $factory = new Factory;

        $factory->fake();

        $factory->start('0')->wait();

        $factory->assertRan('0');
    }

    public function testAssertingProcessesRanInOrder(): void
    {
        $factory = new Factory;
        $factory->fake();

        $factory->run('git fetch');
        $factory->run('git reset --hard origin/main');
        $factory->run('composer install --no-dev');

        $factory->assertRanInOrder([
            'git fetch',
            'git reset --hard origin/main',
            fn ($process) => str_starts_with($process->command, 'composer install'),
        ]);
    }

    public function testReusingAPendingProcessPreservesEachRecordedCommand(): void
    {
        $factory = (new Factory)->fake();
        $process = $factory->newPendingProcess();

        $process->run(['git', 'fetch']);
        $process->start(['git', 'status'])->wait();
        $process->command(['git', 'diff']);

        $factory->assertRanInOrder([['git', 'fetch'], ['git', 'status']]);
    }

    public function testAssertingProcessesRanInOrderFailsWhenOutOfOrder(): void
    {
        $this->expectException(AssertionFailedError::class);

        $factory = new Factory;
        $factory->fake();

        $factory->run('composer install');
        $factory->run('git fetch');

        $factory->assertRanInOrder(['git fetch', 'composer install']);
    }

    public function testAssertingProcessesRanInOrderFailsWhenCountDiffers(): void
    {
        $this->expectException(AssertionFailedError::class);

        $factory = new Factory;
        $factory->fake();

        $factory->run('git fetch');

        $factory->assertRanInOrder(['git fetch', 'composer install']);
    }

    public function testFakeAssertionsWithArrayCommands(): void
    {
        $factory = new Factory;
        $factory->fake();

        $factory->run(['php', 'artisan', 'migrate']);

        $factory->assertRan(['php', 'artisan', 'migrate']);
        $factory->assertRanTimes(['php', 'artisan', 'migrate'], 1);
        $factory->assertNotRan(['php', 'artisan', 'migrate:rollback']);
        $factory->assertDidntRun(['php', 'artisan', 'migrate:rollback']);
        $factory->assertRanInOrder([['php', 'artisan', 'migrate']]);
    }

    public function testAssertingThatNothingRan(): void
    {
        $factory = new Factory;

        $factory->fake();

        $factory->assertNothingRan();
    }

    public function testProcessWithMultipleEnvironmentVariablesAndSequences(): void
    {
        $factory = new Factory;

        $factory->fake([
            'printenv TEST_VAR OTHER_VAR' => $factory->sequence()
                ->push("test_value\nother_value")
                ->push("new_test_value\nnew_other_value"),
        ]);

        $result = $factory->env([
            'TEST_VAR' => 'test_value',
            'OTHER_VAR' => 'other_value',
        ])->run('printenv TEST_VAR OTHER_VAR');

        $this->assertTrue($result->successful());
        $this->assertSame("test_value\nother_value\n", $result->output());

        $result = $factory->env([
            'TEST_VAR' => 'new_test_value',
            'OTHER_VAR' => 'new_other_value',
        ])->run('printenv TEST_VAR OTHER_VAR');

        $this->assertTrue($result->successful());
        $this->assertSame("new_test_value\nnew_other_value\n", $result->output());

        $factory->assertRanTimes(function ($process) {
            return str_contains($process->command, 'printenv TEST_VAR OTHER_VAR');
        }, 2);
    }

    public function testPendingProcessIsMacroable(): void
    {
        PendingProcess::macro('withTestEnvironment', function (): PendingProcess {
            return $this->env(['TEST_VAR' => 'test_value']);
        });

        $factory = new Factory;
        $factory->fake();

        $factory->timeout(10)->withTestEnvironment()->run('printenv TEST_VAR');

        $factory->assertRan(function (PendingProcess $process): bool {
            return $process->environment === ['TEST_VAR' => 'test_value'] && $process->timeout === 10;
        });
    }

    public function testFakeInvokedProcessCommand(): void
    {
        $factory = new Factory;

        $factory->fake([
            '*' => $factory->result('output'),
        ]);

        $process = $factory->start('ls -la');

        $this->assertSame('ls -la', $process->command());
    }

    public function testFakeAcceptsCustomProcessResultContract(): void
    {
        $customResult = Double::for(ProcessResult::class)->strict();
        $customResult->expects('output')->returns("custom stdout\n");
        $customResult->expects('errorOutput')->returns("custom stderr\n");
        $customResult->expects('exitCode')->returns(2);

        $factory = new Factory;
        $factory->fake([
            'sync-cmd' => $customResult,
            'async-cmd' => $customResult,
        ]);

        $this->assertSame($customResult, $factory->run('sync-cmd'));

        $asyncResult = $factory->start('async-cmd')->wait();
        $this->assertSame("custom stdout\n", $asyncResult->output());
        $this->assertSame("custom stderr\n", $asyncResult->errorOutput());
        $this->assertSame(2, $asyncResult->exitCode());
    }

    protected function stopProcess(InvokedProcessContract $process): ?int
    {
        return $process->stop(0);
    }

    protected function processIsRunning(int $processId): bool
    {
        return posix_kill($processId, 0);
    }

    protected function reapProcess(?int $processId, ?InvokedProcessContract $process = null): void
    {
        if ($processId !== null && $this->processIsRunning($processId)) {
            posix_kill($processId, SIGKILL);
        }

        try {
            $process?->stop(0);
        } catch (Throwable) {
        }

        gc_collect_cycles();
    }
}

class ProcessWithoutDestructor extends SymfonyProcess
{
    /**
     * Leave cleanup to explicit stop calls; this fixture never starts a child.
     */
    public function __destruct()
    {
    }
}
