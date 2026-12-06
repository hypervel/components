<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Console;

use ErrorException;
use Hypervel\Console\Command;
use Hypervel\Coroutine\Exceptions\ParallelExecutionException;
use Hypervel\Coroutine\SignalRegistry;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Ssh\Auth\AgentCredential;
use Hypervel\Ssh\Auth\Credential;
use Hypervel\Ssh\Command\StreamType;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Concurrency\AsyncOperation;
use Hypervel\Ssh\Console\ResourceSnapshot;
use Hypervel\Ssh\Console\SoakCommand;
use Hypervel\Ssh\Exceptions\OperationCancelledException;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\Exceptions\TimeoutException;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Pool\PoolManager;
use Hypervel\Ssh\SshManager;
use Hypervel\Ssh\Tunnel\LocalForward;
use Hypervel\Support\Facades\ParallelTesting;
use Hypervel\Tests\Ssh\Fixtures\FilesystemFunctions;
use Hypervel\Tests\Ssh\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

use function array_replace;
use function array_shift;
use function in_array;
use function json_decode;
use function preg_match;

class SoakCommandTest extends TestCase
{
    use VerifiesDoubles;

    protected TestSoakCommand $command;

    protected function setUp(): void
    {
        parent::setUp();

        SoakCommand::flushState();
        FilesystemFunctions::reset();
        $this->command = $this->newCommand();
    }

    protected function tearDown(): void
    {
        SoakCommand::flushState();
        FilesystemFunctions::reset();

        parent::tearDown();
    }

    /**
     * Assert prohibition precedes validation, prompts, and resource work.
     */
    public function testProhibitionPrecedesValidationAndEffects(): void
    {
        SoakCommand::prohibit();

        $status = $this->execute([
            'targets' => ['node-a'],
        ]);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertSame(0, $this->command->credentialResolutions);
        $this->assertSame(0, $this->command->scratchPreparations);
        $this->assertSame([], $this->command->executedScenarios);
        $this->assertStringContainsString('prohibited', $this->tester()->getDisplay());
    }

    /**
     * Assert default and explicit scenarios run after force skips confirmation.
     */
    public function testForceRunsDefaultAndExplicitScenarios(): void
    {
        $status = $this->execute($this->validInput([
            '--force' => true,
        ]));

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame(['commands', 'transfers', 'async-cancel'], $this->command->executedScenarios);
        $this->assertSame(1, $this->command->credentialResolutions);
        $this->assertSame(1, $this->command->scratchPreparations);
        $this->assertSame(1, $this->command->workloadPreparations);
        $this->assertSame(1, $this->command->warmups);
        $this->assertSame(1, $this->command->cleanups);

        $command = $this->newCommand();
        $tester = new CommandTester($command);
        $status = $tester->execute($this->validInput([
            '--scenario' => ['commands', 'transfers'],
            '--iterations' => '3',
            '--concurrency' => '1',
            '--force' => true,
        ]), ['capture_stderr_separately' => true]);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame(['commands', 'transfers'], $command->executedScenarios);
    }

    /**
     * Assert declining confirmation performs no secret or resource work.
     */
    public function testDeclinedConfirmationHasNoCredentialOrResourceEffects(): void
    {
        $status = $this->execute($this->validInput(), ['no']);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertSame(0, $this->command->credentialResolutions);
        $this->assertSame(0, $this->command->scratchPreparations);
        $this->assertSame([], $this->command->executedScenarios);
        $this->assertSame(0, $this->command->cleanups);
        $this->assertStringContainsString('SSH soak test cancelled.', $this->tester()->getDisplay());
    }

    /**
     * Assert confirmation describes per-scenario bounds and effects.
     */
    public function testConfirmationDescribesNonSecretWorkload(): void
    {
        $status = $this->execute($this->validInput([
            '--through' => ['jump@bastion.internal:2200'],
            '--scenario' => ['bastion-churn'],
            '--duration' => '4',
            '--iterations' => '2',
            '--concurrency' => '1',
            '--payload-bytes' => '2048',
            '--pool' => 'tenant',
        ]), ['no']);
        $display = $this->tester()->getDisplay();

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('node-a:22', $display);
        $this->assertStringContainsString('jump@bastion.internal:2200', $display);
        $this->assertStringContainsString('duration per scenario', $display);
        $this->assertStringContainsString('iteration limit per scenario', $display);
        $this->assertStringContainsString('runs sustained remote commands', $display);
    }

    /**
     * Assert soak-specific invalid options fail before credentials resolve.
     */
    public function testRejectsInvalidSoakOptionsBeforeCredentialResolution(): void
    {
        $invalidInputs = [
            ['--scenario' => ['unknown']],
            ['--duration' => '0'],
            ['--iterations' => '0'],
            ['--concurrency' => '0'],
            ['--report-every' => '0'],
            ['--payload-bytes' => '0'],
            ['--scenario' => ['forwarding']],
            ['--scenario' => ['forwarding'], '--echo' => 'missing-port'],
            ['--scenario' => ['mixed']],
            ['--scenario' => ['bastion-churn']],
        ];

        foreach ($invalidInputs as $overrides) {
            $command = $this->newCommand();
            $tester = new CommandTester($command);

            try {
                $tester->execute($this->validInput($overrides + ['--force' => true]));
                $this->fail('An invalid SSH soak request was accepted.');
            } catch (InvalidArgumentException) {
                $this->assertSame(0, $command->credentialResolutions);
                $this->assertSame(0, $command->scratchPreparations);
            }
        }
    }

    /**
     * Assert pool eviction validates its exact-cap prerequisites.
     */
    public function testPoolEvictionRejectsUncappedAndTooSmallRequests(): void
    {
        $this->app->make('config')->set('ssh.max_pooled_sessions', 0);

        try {
            $this->execute($this->validInput([
                '--scenario' => ['pool-eviction'],
                '--force' => true,
            ]));
            $this->fail('An uncapped pool-eviction soak was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('positive ssh.max_pooled_sessions', $exception->getMessage());
        }

        $this->app->make('config')->set('ssh.max_pooled_sessions', 2);

        foreach ([
            ['--concurrency' => '3', '--iterations' => '3'],
            ['--concurrency' => '2', '--iterations' => '2'],
        ] as $overrides) {
            $command = $this->newCommand();
            $tester = new CommandTester($command);

            $this->expectPoolEvictionValidationFailure($tester, $overrides);
        }
    }

    /**
     * Assert a stop request halts admission after the active bounded batch.
     */
    public function testStopRequestAllowsCurrentBoundedBatchToComplete(): void
    {
        $this->command->runRealScenarios = true;
        $this->command->stopAfterFirstBatch = true;

        $status = $this->execute($this->validInput([
            '--scenario' => ['commands'],
            '--duration' => '60',
            '--concurrency' => '3',
            '--force' => true,
        ]));

        $result = $this->command->soakResults()['commands'];

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame([3], $this->command->batchSizes);
        $this->assertSame(3, $result['iterations']);
        $this->assertSame(3, $result['totals']['operations']);
        $this->assertSame(3, $result['reports'][0]['metrics']['operations']);
    }

    /**
     * Assert window drainage preserves whole-scenario streaming totals.
     */
    public function testWindowDrainageDoesNotEraseWholeScenarioTotals(): void
    {
        $this->command->runRealScenarios = true;

        $status = $this->execute($this->validInput([
            '--scenario' => ['commands'],
            '--duration' => '60',
            '--iterations' => '3',
            '--concurrency' => '2',
            '--force' => true,
        ]));

        $result = $this->command->soakResults()['commands'];

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame([2, 1], $this->command->batchSizes);
        $this->assertSame(3, $result['totals']['operations']);
        $this->assertSame(0, $result['totals']['retained_samples']);
        $this->assertSame(3, $result['reports'][0]['metrics']['operations']);
        $this->assertSame(3, $result['reports'][0]['metrics']['retained_samples']);
    }

    /**
     * Assert every selected scenario receives its own iteration bound.
     */
    public function testIterationLimitAppliesPerScenario(): void
    {
        $this->command->runRealScenarios = true;

        $status = $this->execute($this->validInput([
            '--scenario' => ['commands', 'transfers', 'async-cancel'],
            '--duration' => '60',
            '--iterations' => '1',
            '--concurrency' => '1',
            '--force' => true,
        ]));

        $results = $this->command->soakResults();

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame(1, $results['commands']['iterations']);
        $this->assertSame(1, $results['transfers']['iterations']);
        $this->assertSame(1, $results['async-cancel']['iterations']);
    }

    public function testInterruptedCommandReportsPartialResultsAndSignalStatus(): void
    {
        $signals = Double::for(SignalRegistry::class)->strict();
        $signals->expects('register')->resolves(static function (object $owner, array $signals, callable $handler): void {
            $handler(SIGTERM);
        });
        $signals->allows('unregister');
        $this->app->instance(SignalRegistry::class, $signals);
        $this->command->renderRealResults = true;

        $status = $this->execute($this->validInput(['--force' => true, '--json' => true]));
        $payload = json_decode($this->tester()->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertTrue($payload['interrupted']);
        $this->assertSame(128 + SIGTERM, $status);
        $this->assertSame(1, $this->command->cleanups);
    }

    /**
     * Assert JSON evidence never contains hidden password input.
     */
    public function testJsonOutputDoesNotContainSecretInput(): void
    {
        $this->command->resolveRealCredential = true;
        $this->command->renderRealResults = true;

        $status = $this->execute([
            'targets' => ['node-a'],
            '--username' => 'deploy',
            '--password' => true,
            '--scenario' => ['commands'],
            '--duration' => '1',
            '--iterations' => '1',
            '--concurrency' => '1',
            '--report-every' => '1',
            '--payload-bytes' => '1',
            '--json' => true,
        ], ['yes', 'soak-password-secret']);

        $display = $this->tester()->getDisplay();
        $errorOutput = $this->tester()->getErrorOutput();
        $payload = json_decode($display, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame('ssh:soak', $payload['command']);
        $this->assertSame('password', $payload['configuration']['auth_method']);
        $this->assertStringContainsString('node-a:22', $errorOutput);
        $this->assertStringContainsString('runs sustained remote commands', $errorOutput);
        $this->assertStringContainsString('Run this SSH soak test?', $errorOutput);
        $this->assertStringContainsString('SSH password', $errorOutput);
        $this->assertStringNotContainsString('soak-password-secret', $display);
        $this->assertStringNotContainsString('soak-password-secret', $errorOutput);
    }

    /**
     * Assert declining a JSON soak leaves stdout empty.
     */
    public function testDeclinedJsonConfirmationUsesOnlyErrorOutput(): void
    {
        $status = $this->execute($this->validInput([
            '--json' => true,
        ]), ['no']);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertSame('', $this->tester()->getDisplay());
        $this->assertStringContainsString('node-a:22', $this->tester()->getErrorOutput());
        $this->assertStringContainsString('SSH soak test cancelled.', $this->tester()->getErrorOutput());
        $this->assertSame(0, $this->command->credentialResolutions);
    }

    /**
     * Assert transfer and forward setup failures remain in branch evidence.
     */
    public function testSetupFailuresAreRecordedForTransfersAndForwarding(): void
    {
        $this->command->configureBatch();
        $setupException = new RuntimeException('connection setup failed');
        $this->command->connectionException = $setupException;

        foreach (['transfer', 'forwarding'] as $batch) {
            $caughtException = null;

            try {
                $batch === 'transfer'
                    ? $this->command->runTransferBatchForTest()
                    : $this->command->runForwardingBatchForTest();
            } catch (ParallelExecutionException $exception) {
                $caughtException = $exception;
            }

            $this->assertInstanceOf(ParallelExecutionException::class, $caughtException);
            $this->assertSame($setupException, $caughtException->getThrowables()[0]);
            $this->assertTrue($this->command->lastMeasurements[0]['failed']);
            $this->assertSame(0, $this->command->lastMeasurements[0]['bytes']);
        }
    }

    /**
     * Assert forwarding cleanup cannot replace the operation failure.
     */
    public function testForwardingOperationFailureWinsOverStopFailure(): void
    {
        $this->command->configureBatch();
        $this->command->forwardStartException = new RuntimeException('forward operation failed');
        $this->command->forwardStopException = new RuntimeException('forward cleanup failed');

        try {
            $this->command->runForwardingBatchForTest();
            $this->fail('The forwarding operation failure was not surfaced.');
        } catch (ParallelExecutionException $exception) {
            $this->assertSame('forward operation failed', $exception->getThrowables()[0]->getMessage());
            $this->assertTrue($this->command->lastMeasurements[0]['failed']);
            $this->assertSame(0, $this->command->lastMeasurements[0]['bytes']);
        }
    }

    /**
     * Assert async cancellation waits for readiness and drains every handle.
     */
    public function testAsyncCancellationWaitsForReadinessAndDrainsEveryHandle(): void
    {
        $manager = new TestSoakSshManager($this->app);
        $command = $this->newCommand($manager);
        $command->configureBatch();
        $command->asyncBehavior = new TestSoakAsyncBehavior;

        $command->runAsyncBatchForTest(2);

        $this->assertSame(2, $command->asyncBehavior->attempts);
        $this->assertSame(2, $command->asyncBehavior->drainAttempts);
        $this->assertSame(1, $manager->cancelCalls);
        $this->assertCount(2, $command->lastMeasurements);
        $this->assertFalse($command->lastMeasurements[0]['failed']);
        $this->assertFalse($command->lastMeasurements[1]['failed']);
    }

    /**
     * Assert one ready operation lets the complete group cancel and drain.
     */
    public function testAsyncCancellationDoesNotWaitForEveryHandleToBecomeReady(): void
    {
        $manager = new TestSoakSshManager($this->app);
        $command = $this->newCommand($manager);
        $command->configureBatch();
        $command->asyncBehavior = new TestSoakAsyncBehavior;
        $command->asyncBehavior->readyAttempts = [1];

        $command->runAsyncBatchForTest(3);

        $this->assertSame(3, $command->asyncBehavior->attempts);
        $this->assertSame(3, $command->asyncBehavior->drainAttempts);
        $this->assertSame(1, $manager->cancelCalls);
        $this->assertCount(3, $command->lastMeasurements);
        $this->assertGreaterThan(0, $command->lastMeasurements[0]['bytes']);
        $this->assertSame(0, $command->lastMeasurements[1]['bytes']);
        $this->assertSame(0, $command->lastMeasurements[2]['bytes']);
        $this->assertFalse($command->lastMeasurements[0]['failed']);
        $this->assertFalse($command->lastMeasurements[1]['failed']);
        $this->assertFalse($command->lastMeasurements[2]['failed']);
    }

    /**
     * Assert an operation failure wins over a synthetic batch readiness timeout.
     */
    public function testAsyncCancellationSurfacesRealFailureWhenNoHandleBecomesReady(): void
    {
        $this->app->make('config')->set('ssh.defaults.read_timeout', 1);
        $manager = new TestSoakSshManager($this->app);
        $command = $this->newCommand($manager);
        $command->configureBatch();
        $command->asyncBehavior = new TestSoakAsyncBehavior;
        $command->asyncBehavior->readyAttempts = [];
        $command->asyncBehavior->failOnWaitAttempt = 1;

        try {
            $command->runAsyncBatchForTest(1);
            $this->fail('The async operation failure was hidden by the ready-marker timeout.');
        } catch (RuntimeException $exception) {
            $this->assertSame('async operation failed', $exception->getMessage());
        }

        $this->assertSame(1, $command->asyncBehavior->drainAttempts);
        $this->assertSame(1, $manager->cancelCalls);
        $this->assertTrue($command->lastMeasurements[0]['failed']);
        $this->assertSame(0, $command->lastMeasurements[0]['bytes']);
    }

    /**
     * Assert a cancellation-only batch without a marker reports readiness failure.
     */
    public function testAsyncCancellationRequiresOneReadyHandlePerBatch(): void
    {
        $this->app->make('config')->set('ssh.defaults.read_timeout', 1);
        $manager = new TestSoakSshManager($this->app);
        $command = $this->newCommand($manager);
        $command->configureBatch();
        $command->asyncBehavior = new TestSoakAsyncBehavior;
        $command->asyncBehavior->readyAttempts = [];

        try {
            $command->runAsyncBatchForTest(1);
            $this->fail('An async-cancellation batch without a ready operation was accepted.');
        } catch (TimeoutException $exception) {
            $this->assertStringContainsString('batch did not publish a ready marker', $exception->getMessage());
        }

        $this->assertSame(1, $command->asyncBehavior->drainAttempts);
        $this->assertSame(1, $manager->cancelCalls);
        $this->assertFalse($command->lastMeasurements[0]['failed']);
        $this->assertSame(0, $command->lastMeasurements[0]['bytes']);
    }

    /**
     * Assert an operation completing during cancellation fails the soak.
     */
    public function testAsyncCancellationRejectsOperationThatCompletesDuringDrain(): void
    {
        $manager = new TestSoakSshManager($this->app);
        $command = $this->newCommand($manager);
        $command->configureBatch();
        $command->asyncBehavior = new TestSoakAsyncBehavior;
        $command->asyncBehavior->succeedOnWaitAttempt = 1;

        try {
            $command->runAsyncBatchForTest(1);
            $this->fail('An async operation that completed during cancellation was accepted.');
        } catch (SshException $exception) {
            $this->assertStringContainsString('completed instead of being cancelled', $exception->getMessage());
        }

        $this->assertSame(1, $command->asyncBehavior->drainAttempts);
        $this->assertSame(1, $manager->cancelCalls);
        $this->assertTrue($command->lastMeasurements[0]['failed']);
        $this->assertGreaterThan(0, $command->lastMeasurements[0]['bytes']);
    }

    /**
     * Assert async creation failure is measured without mislabeling a cancelled sibling.
     */
    public function testAsyncCreationFailurePreservesCancelledSiblingEvidence(): void
    {
        $manager = new TestSoakSshManager($this->app);
        $command = $this->newCommand($manager);
        $command->configureBatch();
        $command->asyncBehavior = new TestSoakAsyncBehavior;
        $command->asyncBehavior->failOnAttempt = 2;

        try {
            $command->runAsyncBatchForTest(2);
            $this->fail('The async creation failure was not surfaced.');
        } catch (RuntimeException $exception) {
            $this->assertSame('async creation failed', $exception->getMessage());
        }

        $this->assertSame(1, $manager->cancelCalls);
        $this->assertSame(1, $command->asyncBehavior->drainAttempts);
        $this->assertFalse($command->lastMeasurements[0]['failed']);
        $this->assertTrue($command->lastMeasurements[1]['failed']);
    }

    /**
     * Assert local cleanup failure cannot skip pool flushing.
     */
    public function testLocalScratchFailureStillFlushesPools(): void
    {
        $directory = ParallelTesting::tempDir('SoakCommandCleanupTest');
        $filesystem = new Filesystem;
        $filesystem->deleteDirectory($directory);
        $filesystem->makeDirectory($directory, 0700, true);
        $failure = new ErrorException('scandir warning');
        FilesystemFunctions::failNext('scandir', $failure);

        $poolManager = Double::for(PoolManager::class)->strict();
        $poolManager->expects('purgeAll');
        $this->app->instance(PoolManager::class, $poolManager);
        $this->command->resourceSnapshots = [
            new ResourceSnapshot(1, 1, null, null, 1, 0),
        ];

        try {
            $exception = $this->command->runRealCleanup($directory);

            $this->assertNotNull($exception);
            $this->assertInstanceOf(SshException::class, $exception);
            $this->assertSame("Unable to enumerate SSH soak scratch directory [{$directory}].", $exception->getMessage());
            $this->assertSame($failure, $exception->getPrevious());
        } finally {
            $filesystem->deleteDirectory($directory);
        }
    }

    /**
     * Assert scratch-directory warnings retain the SSH exception contract.
     */
    public function testScratchDirectoryWarningThrowsSshException(): void
    {
        $failure = new ErrorException('mkdir warning');
        FilesystemFunctions::failNext('mkdir', $failure);

        try {
            $this->command->prepareRealScratchPaths();
            $this->fail('Expected the scratch-directory warning to be normalized.');
        } catch (SshException $exception) {
            $this->assertStringStartsWith('Unable to create SSH soak scratch directory [', $exception->getMessage());
            $this->assertSame($failure, $exception->getPrevious());
        }
    }

    /**
     * Assert final cleanup enforces session and coroutine invariants.
     */
    public function testCleanupEnforcesFinalSessionAndCoroutineInvariants(): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $poolManager->expects('purgeAll')->times(2);
        $this->app->instance(PoolManager::class, $poolManager);

        $this->command->resourceSnapshots = [
            new ResourceSnapshot(1, 1, null, null, 1, 1),
        ];
        $exception = $this->command->runRealCleanup();

        $this->assertNotNull($exception);
        $this->assertStringContainsString('pooled session reservations', $exception->getMessage());

        $this->command->setBaseline(new ResourceSnapshot(1, 1, null, null, 1, 0));
        $this->command->resourceSnapshots = [
            new ResourceSnapshot(1, 1, null, null, 2, 0),
        ];
        $exception = $this->command->runRealCleanup();

        $this->assertNotNull($exception);
        $this->assertStringContainsString('coroutines active', $exception->getMessage());
    }

    /**
     * Assert a per-scenario coroutine mismatch names its owner.
     */
    public function testScenarioCoroutineBaselineFailureIsAttributed(): void
    {
        $this->command->setBaseline(new ResourceSnapshot(1, 1, null, null, 1, 0));
        $this->command->resourceSnapshots = [
            new ResourceSnapshot(1, 1, null, null, 2, 0),
        ];

        $this->expectExceptionMessage('scenario [forwarding] left [2] coroutines active');

        $this->command->assertScenarioBaselineForTest('forwarding');
    }

    /**
     * Assert the first operation failure wins over cleanup failure.
     */
    public function testOperationFailureWinsOverCleanupFailure(): void
    {
        $this->command->scenarioException = new RuntimeException('operation failed');
        $this->command->cleanupException = new RuntimeException('cleanup failed');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('operation failed');

        try {
            $this->execute($this->validInput([
                '--scenario' => ['commands'],
                '--force' => true,
            ]));
        } finally {
            $this->assertSame(1, $this->command->cleanups);
        }
    }

    /**
     * Get valid soak input.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    protected function validInput(array $overrides = []): array
    {
        return array_replace([
            'targets' => ['node-a'],
            '--username' => 'deploy',
            '--agent' => true,
            '--duration' => '1',
            '--concurrency' => '1',
            '--report-every' => '10',
            '--payload-bytes' => '1024',
        ], $overrides);
    }

    /**
     * Execute the soak command.
     *
     * @param array<string, mixed> $input
     * @param list<string> $answers
     */
    protected function execute(array $input, array $answers = []): int
    {
        $tester = new CommandTester($this->command);
        $tester->setInputs($answers);
        $this->app->instance(CommandTester::class, $tester);

        return $tester->execute($input, ['capture_stderr_separately' => true]);
    }

    /**
     * Get the tester for the current command.
     */
    protected function tester(): CommandTester
    {
        return $this->app->make(CommandTester::class);
    }

    /**
     * Create a fresh test command.
     */
    protected function newCommand(?SshManager $manager = null): TestSoakCommand
    {
        $command = new TestSoakCommand(
            $manager ?? $this->app->make(SshManager::class),
            $this->app->make('config'),
        );
        $command->setHypervel($this->app);

        return $command;
    }

    /**
     * Assert one pool-eviction input fails validation.
     *
     * @param array<string, mixed> $overrides
     */
    protected function expectPoolEvictionValidationFailure(CommandTester $tester, array $overrides): void
    {
        try {
            $tester->execute($this->validInput($overrides + [
                '--scenario' => ['pool-eviction'],
                '--force' => true,
            ]));
            $this->fail('An invalid pool-eviction soak was accepted.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}

class TestSoakCommand extends SoakCommand
{
    public int $credentialResolutions = 0;

    public int $scratchPreparations = 0;

    public int $workloadPreparations = 0;

    public int $warmups = 0;

    /** @var list<string> */
    public array $executedScenarios = [];

    public int $cleanups = 0;

    public bool $runRealScenarios = false;

    public bool $resolveRealCredential = false;

    public bool $renderRealResults = false;

    public bool $stopAfterFirstBatch = false;

    /** @var list<int> */
    public array $batchSizes = [];

    public ?Throwable $scenarioException = null;

    public ?Throwable $cleanupException = null;

    public ?Throwable $connectionException = null;

    public ?Throwable $forwardStartException = null;

    public ?Throwable $forwardStopException = null;

    /** @var array<int, array{duration: int, bytes: int, failed: bool}> */
    public array $lastMeasurements = [];

    /** @var list<ResourceSnapshot> */
    public array $resourceSnapshots = [];

    public ?TestSoakAsyncBehavior $asyncBehavior = null;

    /**
     * Get recorded scenario results.
     *
     * @return array<string, array<string, mixed>>
     */
    public function soakResults(): array
    {
        return $this->results;
    }

    /**
     * Configure direct batch tests without console I/O.
     */
    public function configureBatch(): void
    {
        $this->sshTargets = [[
            'host' => 'node-a',
            'port' => 22,
            'endpoint' => 'node-a:22',
        ]];
        $this->sshUsername = 'deploy';
        $this->credential = new AgentCredential;
        $this->echoEndpoint = ['echo.internal', 9000];
        $this->payloadBytes = 64;
        $this->runId = 'test-run';
    }

    /**
     * Run the transfer batch and retain its measurements.
     */
    public function runTransferBatchForTest(): void
    {
        $measurements = [];

        try {
            $this->runTransferBatch(0, 1, $measurements);
        } finally {
            $this->lastMeasurements = $measurements;
        }
    }

    /**
     * Run the forwarding batch and retain its measurements.
     */
    public function runForwardingBatchForTest(): void
    {
        $measurements = [];

        try {
            $this->runForwardingBatch(0, 1, $measurements);
        } finally {
            $this->lastMeasurements = $measurements;
        }
    }

    /**
     * Run the async-cancellation batch and retain its measurements.
     */
    public function runAsyncBatchForTest(int $batchSize): void
    {
        $measurements = [];

        try {
            $this->runAsyncCancellationBatch(0, $batchSize, $measurements);
        } finally {
            $this->lastMeasurements = $measurements;
        }
    }

    /**
     * Run real cleanup with controlled local scratch ownership.
     */
    public function runRealCleanup(?string $directory = null): ?Throwable
    {
        $this->localScratchDirectory = $directory;

        return parent::cleanup();
    }

    /**
     * Prepare real scratch paths through the soak owner.
     */
    public function prepareRealScratchPaths(): void
    {
        parent::prepareScratchPaths();
    }

    /**
     * Set the resource baseline.
     */
    public function setBaseline(ResourceSnapshot $baseline): void
    {
        $this->baseline = $baseline;
    }

    /**
     * Assert a scenario's coroutine baseline.
     */
    public function assertScenarioBaselineForTest(string $scenario): void
    {
        $this->assertScenarioCoroutineBaseline($scenario);
    }

    /**
     * Resolve a controlled test credential.
     */
    protected function resolveSshCredential(): Credential
    {
        ++$this->credentialResolutions;

        return $this->resolveRealCredential
            ? parent::resolveSshCredential()
            : new AgentCredential;
    }

    /**
     * Avoid filesystem effects in command-flow tests.
     */
    protected function prepareScratchPaths(): void
    {
        ++$this->scratchPreparations;
    }

    /**
     * Avoid payload and remote effects in command-flow tests.
     */
    protected function prepareWorkload(): void
    {
        ++$this->workloadPreparations;
    }

    /**
     * Avoid a real SSH warmup in command-flow tests.
     */
    protected function warmUp(): void
    {
        ++$this->warmups;
    }

    /**
     * Record scenario dispatch or run its real bounded loop.
     */
    protected function runScenario(string $scenario): void
    {
        $this->executedScenarios[] = $scenario;

        if ($this->scenarioException !== null) {
            throw $this->scenarioException;
        }

        if ($this->runRealScenarios) {
            parent::runScenario($scenario);
        }
    }

    /**
     * Produce deterministic joined measurements for scenario-loop tests.
     */
    protected function runScenarioBatch(
        string $scenario,
        int $operationOffset,
        int $batchSize,
        int $batch,
        array &$measurements,
    ): void {
        $this->batchSizes[] = $batchSize;

        for ($index = 0; $index < $batchSize; ++$index) {
            $measurements[$operationOffset + $index] = [
                'duration' => 1_000_000,
                'bytes' => 16,
                'failed' => false,
            ];
        }

        if ($this->stopAfterFirstBatch) {
            $this->stopping = true;
        }
    }

    /**
     * Return controlled cleanup for command-flow tests.
     */
    protected function cleanup(): ?Throwable
    {
        ++$this->cleanups;

        return $this->cleanupException;
    }

    /**
     * Avoid console rendering in command-flow tests.
     */
    protected function displayResults(): void
    {
        if ($this->renderRealResults) {
            parent::displayResults();
        }
    }

    /**
     * Return controlled process resource evidence.
     */
    protected function captureResources(): ResourceSnapshot
    {
        return array_shift($this->resourceSnapshots)
            ?? new ResourceSnapshot(1, 1, null, null, 1, 0);
    }

    /**
     * Build controlled pending connections for batch failure tests.
     */
    protected function newSshConnection(
        array $target,
        Credential $credential,
        bool $pooled = true,
        ?string $group = null,
    ): PendingConnection {
        if ($this->connectionException !== null) {
            throw $this->connectionException;
        }

        if ($this->forwardStartException !== null && $this->forwardStopException !== null) {
            return new TestSoakForwardingPendingConnection(
                $this->ssh,
                $target['host'],
                $this->forwardStartException,
                $this->forwardStopException,
            );
        }

        if ($this->asyncBehavior !== null) {
            return new TestSoakPendingConnection(
                $this->ssh,
                $target['host'],
                $this->asyncBehavior,
                $group,
            );
        }

        return parent::newSshConnection($target, $credential, $pooled, $group);
    }
}

class TestSoakForwardingPendingConnection extends PendingConnection
{
    public function __construct(
        SshManager $manager,
        string $target,
        protected Throwable $startException,
        protected Throwable $stopException,
    ) {
        parent::__construct($manager, $target);
    }

    /**
     * Return a controlled local forward.
     */
    public function forwardLocal(string $listen, string $to): LocalForward
    {
        return new TestSoakLocalForward($this, $this->startException, $this->stopException);
    }
}

class TestSoakLocalForward extends LocalForward
{
    public function __construct(
        PendingConnection $connection,
        protected Throwable $startException,
        protected Throwable $stopException,
    ) {
        parent::__construct($connection, '127.0.0.1', 0, 'echo.internal', 9000);
    }

    /**
     * Fail after ownership has passed to the caller.
     */
    public function start(): static
    {
        throw $this->startException;
    }

    /**
     * Fail the controlled cleanup path.
     */
    public function stop(): void
    {
        throw $this->stopException;
    }
}

class TestSoakSshManager extends SshManager
{
    public int $cancelCalls = 0;

    /**
     * Record local cancellation without a live registry.
     */
    public function cancelLocalGroup(string $group): void
    {
        ++$this->cancelCalls;
    }
}

class TestSoakAsyncBehavior
{
    public int $attempts = 0;

    public int $drainAttempts = 0;

    public ?int $failOnAttempt = null;

    public ?int $failOnWaitAttempt = null;

    public ?int $succeedOnWaitAttempt = null;

    /** @var null|list<int> */
    public ?array $readyAttempts = null;
}

class TestSoakPendingConnection extends PendingConnection
{
    public function __construct(
        SshManager $manager,
        string $target,
        protected TestSoakAsyncBehavior $behavior,
        ?string $group,
    ) {
        parent::__construct($manager, $target);

        $this->group($group);
    }

    /**
     * Return a ready operation that resolves as cancelled.
     */
    public function runAsync(string $command, ?callable $output = null, bool $capture = true): AsyncOperation
    {
        $attempt = ++$this->behavior->attempts;

        if ($this->behavior->failOnAttempt === $attempt) {
            throw new RuntimeException('async creation failed');
        }

        if ($this->behavior->readyAttempts === null || in_array($attempt, $this->behavior->readyAttempts, true)) {
            preg_match("/printf %s '([^']+)'/", $command, $matches);
            $marker = $matches[1] ?? throw new RuntimeException('The async ready marker was not present.');
            $output?->__invoke(StreamType::Stdout, $marker);
        }

        $operation = new TestSoakAsyncOperation("async-{$attempt}", $this->getGroup(), $this->behavior);

        if ($this->behavior->succeedOnWaitAttempt === $attempt) {
            $operation->succeed(CommandResult::success());

            return $operation;
        }

        $operation->fail($this->behavior->failOnWaitAttempt === $attempt
            ? new RuntimeException('async operation failed')
            : new OperationCancelledException("The SSH operation [async-{$attempt}] was cancelled."));

        return $operation;
    }
}

class TestSoakAsyncOperation extends AsyncOperation
{
    public function __construct(string $id, ?string $group, protected TestSoakAsyncBehavior $behavior)
    {
        parent::__construct($id, $group);
    }

    /**
     * Record that the soak drained this handle.
     */
    public function wait(): CommandResult
    {
        ++$this->behavior->drainAttempts;

        return parent::wait();
    }
}
