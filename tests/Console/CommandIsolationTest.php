<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console;

use Hypervel\Console\Command;
use Hypervel\Console\CommandMutex;
use Hypervel\Console\Events\AfterExecute;
use Hypervel\Console\Events\AfterHandle;
use Hypervel\Console\Events\BeforeExecute;
use Hypervel\Console\Events\BeforeHandle;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Console\Isolatable;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function array_keys;

class CommandIsolationTest extends TestCase
{
    use VerifiesDoubles;

    protected Command $command;

    protected CommandMutex $commandMutex;

    /**
     * Set up an isolatable command and its mutex.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->command = new class extends Command implements Isolatable {
            public int $ran = 0;

            /**
             * Execute the command.
             */
            public function __invoke(): void
            {
                ++$this->ran;
            }
        };
        $this->command->setHypervel($this->app);

        $this->commandMutex = new CommandMutex(CoordinationCache::make());

        $this->app->instance(CommandMutex::class, $this->commandMutex);
    }

    public function testCanRunIsolatedCommandIfNotBlocked(): void
    {
        $this->runCommand();

        $this->assertEquals(1, $this->command->ran);
    }

    public function testCannotRunIsolatedCommandIfBlocked(): void
    {
        $this->commandMutex->acquire($this->command);

        $this->runCommand();

        $this->assertEquals(0, $this->command->ran);
    }

    public function testBlockedIsolatedCommandNormalizesItsConfiguredExitCode(): void
    {
        $this->commandMutex->acquire($this->command);

        $exitCode = $this->command->run(
            new ArrayInput(['--isolated' => 300]),
            new NullOutput,
        );

        $this->assertSame(Command::INVALID, $exitCode);
        $this->assertSame(0, $this->command->ran);
    }

    public function testCanRunCommandAgainAfterOtherCommandFinished(): void
    {
        $this->runCommand();
        $this->runCommand();

        $this->assertEquals(2, $this->command->ran);
    }

    public function testCanRunCommandAgainNonAutomated(): void
    {
        $this->commandMutex->acquire($this->command);

        $this->runCommand(false);

        $this->assertEquals(1, $this->command->ran);
    }

    public function testExpiredCommandCannotReleaseItsSuccessorsLock(): void
    {
        $this->app->make(Dispatcher::class)->listen(AfterExecute::class, function (): void {
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(61));
            $this->assertNotNull($this->commandMutex->acquire($this->command));
        });

        $this->runCommand();

        $this->assertTrue($this->commandMutex->exists($this->command));
    }

    public function testCommandReleasesTheExactLockThatItAcquired(): void
    {
        $resolutions = 0;
        $lock = Double::for(Lock::class)->strict();
        $lock->expects('acquire')->returns(true);
        $lock->expects('release')->returns(true);

        $this->app->bind(CommandMutex::class, function () use ($lock, &$resolutions) {
            ++$resolutions;

            return new CommandMutex(CoordinationCache::withLock($lock));
        });

        $this->runCommand();

        $this->assertSame(1, $resolutions);
    }

    public function testExtendedHandlerLifecycleSharesInvocationWidePhases(): void
    {
        $command = new class extends Command implements Isolatable {
            public int $ran = 0;

            public function __invoke(): void
            {
                ++$this->ran;
            }

            protected function executeCommand(InputInterface $input, OutputInterface $output): int
            {
                parent::executeCommand($input, $output);

                return parent::executeCommand($input, $output);
            }
        };
        $command->setHypervel($this->app);
        $events = [
            BeforeExecute::class => 0,
            BeforeHandle::class => 0,
            AfterHandle::class => 0,
            AfterExecute::class => 0,
        ];

        foreach (array_keys($events) as $event) {
            $this->app->make(Dispatcher::class)->listen(
                $event,
                static function () use (&$events, $event): void {
                    ++$events[$event];
                },
            );
        }

        $this->mockIsolationLock()->expects('release')->returns(true);

        $command->run(
            new ArrayInput(['--isolated' => true]),
            new NullOutput,
        );

        $this->assertSame(2, $command->ran);
        $this->assertSame(1, $events[BeforeExecute::class]);
        $this->assertSame(2, $events[BeforeHandle::class]);
        $this->assertSame(2, $events[AfterHandle::class]);
        $this->assertSame(1, $events[AfterExecute::class]);
    }

    public function testAfterExecuteFailureStillReleasesMutex(): void
    {
        $this->mockIsolationLock()->expects('release')->returns(true);

        $this->app->make(Dispatcher::class)->listen(
            AfterExecute::class,
            fn () => throw new RuntimeException('after execute failed')
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('after execute failed');

        $this->runCommand();
    }

    public function testCommandFailureRemainsPrimaryWhenTerminalPhasesFail(): void
    {
        $command = new class extends Command implements Isolatable {
            public function __invoke(): void
            {
                throw new RuntimeException('command failed');
            }
        };
        $command->setHypervel($this->app);

        $this->mockIsolationLock()->expects('release')->throws(new RuntimeException('mutex release failed'));

        $this->app->make(Dispatcher::class)->listen(
            AfterExecute::class,
            fn () => throw new RuntimeException('after execute failed')
        );

        try {
            $command->run(new ArrayInput(['--isolated' => true]), new NullOutput);
            $this->fail('The command exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('command failed', $exception->getMessage());
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAfterExecuteCancellationSupersedesAnOrdinaryCommandFailureAndStillReleasesTheMutex(bool $cleanupThrows): void
    {
        $command = new class extends Command implements Isolatable {
            public function __invoke(): void
            {
                throw new RuntimeException('command failed');
            }
        };
        $command->setHypervel($this->app);
        $cancellation = new CanceledException('canceled');
        $cleanup = $cleanupThrows ? new RuntimeException('Observer cleanup failed.') : null;

        $this->mockIsolationLock()->expects('release')->returns(true);
        $this->app->make(Dispatcher::class)->listen(
            AfterExecute::class,
            static function () use ($cancellation, $cleanup): never {
                try {
                    throw $cancellation;
                } finally {
                    if ($cleanup !== null) {
                        throw $cleanup;
                    }
                }
            },
        );

        try {
            $command->run(new ArrayInput(['--isolated' => true]), new NullOutput);
            $this->fail('Expected the after-execute observer to preserve cancellation.');
        } catch (Throwable $exception) {
            $this->assertSame($cleanup ?? $cancellation, $exception);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testMutexCancellationSupersedesAnOrdinaryCommandFailure(bool $cleanupThrows): void
    {
        $command = new class extends Command implements Isolatable {
            public function __invoke(): void
            {
                throw new RuntimeException('command failed');
            }
        };
        $command->setHypervel($this->app);
        $cancellation = new CanceledException('canceled');
        $cleanup = $cleanupThrows ? new RuntimeException('Mutex cleanup failed.') : null;

        $this->mockIsolationLock()->expects('release')->resolves(static function () use ($cancellation, $cleanup): never {
            try {
                throw $cancellation;
            } finally {
                if ($cleanup !== null) {
                    throw $cleanup;
                }
            }
        });

        try {
            $command->run(new ArrayInput(['--isolated' => true]), new NullOutput);
            $this->fail('Expected mutex release to preserve cancellation.');
        } catch (Throwable $exception) {
            $this->assertSame($cleanup ?? $cancellation, $exception);
        }
    }

    public function testCommandCancellationStillRunsAfterExecuteAndReleasesTheMutex(): void
    {
        $cancellation = new CanceledException('canceled');
        $command = new class($cancellation) extends Command implements Isolatable {
            public function __construct(private readonly CanceledException $cancellation)
            {
                parent::__construct('cancelling');
            }

            public function __invoke(): void
            {
                throw $this->cancellation;
            }
        };
        $command->setHypervel($this->app);
        $observed = null;

        $this->mockIsolationLock()->expects('release')->returns(true);
        $this->app->make(Dispatcher::class)->listen(
            AfterExecute::class,
            function (AfterExecute $event) use (&$observed): void {
                $observed = $event->throwable;
            },
        );

        try {
            $command->run(new ArrayInput(['--isolated' => true]), new NullOutput);
            $this->fail('Expected command execution to preserve cancellation.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame($cancellation, $observed);
    }

    private function mockIsolationLock(): Lock&DoubleInterface
    {
        $lock = Double::for(Lock::class)->strict();
        $lock->expects('acquire')->returns(true);
        $this->app->instance(CommandMutex::class, new CommandMutex(CoordinationCache::withLock($lock)));

        return $lock;
    }

    /**
     * Run the command with optional isolation.
     */
    protected function runCommand(bool $withIsolated = true): void
    {
        $input = new ArrayInput(['--isolated' => $withIsolated]);
        $output = new NullOutput;
        $this->command->run($input, $output);
    }
}
