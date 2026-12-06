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
use Hypervel\Ssh\Console\BenchmarkCommand;
use Hypervel\Ssh\Events\FileDownloaded;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Pool\PoolManager;
use Hypervel\Ssh\SshManager;
use Hypervel\Ssh\Tunnel\Tunnel;
use Hypervel\Support\Facades\ParallelTesting;
use Hypervel\Tests\Ssh\Fixtures\FilesystemFunctions;
use Hypervel\Tests\Ssh\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Override;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

use function array_filter;
use function array_map;
use function array_replace;
use function array_values;
use function count;
use function file_put_contents;
use function is_resource;
use function json_decode;
use function stream_wrapper_unregister;

class BenchmarkCommandTest extends TestCase
{
    use VerifiesDoubles;

    protected const string STREAM_SCHEME = 'ssh-benchmark-command-test';

    protected TestBenchmarkCommand $command;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(stream_wrapper_register(self::STREAM_SCHEME, RejectsBlockingModeStream::class));
        BenchmarkCommand::flushState();
        FilesystemFunctions::reset();
        $this->command = new TestBenchmarkCommand(
            $this->app->make(SshManager::class),
            $this->app->make('config'),
        );
        $this->command->setHypervel($this->app);
    }

    #[Override]
    protected function tearDown(): void
    {
        stream_wrapper_unregister(self::STREAM_SCHEME);
        BenchmarkCommand::flushState();
        FilesystemFunctions::reset();

        parent::tearDown();
    }

    /**
     * Assert prohibition precedes all command validation and effects.
     */
    public function testProhibitionPrecedesValidationAndEffects(): void
    {
        BenchmarkCommand::prohibit();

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
     * Assert force skips confirmation but never skips workload validation.
     */
    public function testForceSkipsConfirmationAndRunsValidatedScenarios(): void
    {
        $status = $this->execute($this->validInput([
            '--scenario' => ['fresh', 'pooled'],
            '--force' => true,
        ]));

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame(1, $this->command->credentialResolutions);
        $this->assertSame(1, $this->command->scratchPreparations);
        $this->assertSame(['fresh', 'pooled'], $this->command->executedScenarios);
        $this->assertSame(1, $this->command->resultDisplays);
        $this->assertSame(1, $this->command->cleanups);
        $this->assertStringNotContainsString('Run this SSH benchmark?', $this->tester()->getErrorOutput());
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
        $this->assertStringContainsString('SSH benchmark cancelled.', $this->tester()->getDisplay());
    }

    /**
     * Assert confirmation describes the complete non-secret workload.
     */
    public function testConfirmationDescribesNonSecretWorkload(): void
    {
        $status = $this->execute($this->validInput([
            '--through' => ['jump@bastion.internal:2200'],
            '--scenario' => ['transfer'],
            '--group' => 'tenant-a',
            '--pool' => 'tenant',
            '--warmups' => '2',
            '--rounds' => '4',
            '--concurrency' => '3',
            '--payload-bytes' => '2048',
            '--capture' => 'both',
        ]), ['no']);

        $display = $this->tester()->getDisplay();

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('node-a:22', $display);
        $this->assertStringContainsString('jump@bastion.internal:2200', $display);
        $this->assertStringContainsString('transfer', $display);
        $this->assertStringContainsString('tenant', $display);
        $this->assertStringContainsString('2048', $display);
        $this->assertStringContainsString('runs remote commands', $display);
    }

    /**
     * Assert benchmark-specific invalid options fail before credentials resolve.
     */
    public function testRejectsInvalidBenchmarkOptionsBeforeCredentialResolution(): void
    {
        $invalidInputs = [
            ['--scenario' => ['unknown']],
            ['--warmups' => '-1'],
            ['--rounds' => '0'],
            ['--concurrency' => '0'],
            ['--payload-bytes' => '0'],
            ['--capture' => 'sometimes'],
            ['--scenario' => ['tunnel']],
            ['--scenario' => ['tunnel'], '--echo' => 'missing-port'],
        ];

        foreach ($invalidInputs as $overrides) {
            $command = $this->newCommand();
            $tester = new CommandTester($command);

            try {
                $tester->execute($this->validInput($overrides + ['--force' => true]));
                $this->fail('An invalid SSH benchmark request was accepted.');
            } catch (InvalidArgumentException) {
                $this->assertSame(0, $command->credentialResolutions);
                $this->assertSame(0, $command->scratchPreparations);
            }
        }
    }

    /**
     * Assert exact benchmark sample counts are bounded.
     */
    public function testRejectsRequestsAboveTheExactSampleLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('more than 10000 samples');

        $this->execute($this->validInput([
            '--scenario' => ['fresh'],
            '--rounds' => '10001',
            '--force' => true,
        ]));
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
     * Assert JSON output contains evidence without hidden password input.
     */
    public function testJsonOutputDoesNotContainSecretInput(): void
    {
        $this->command->resolveRealCredential = true;
        $this->command->renderRealResults = true;

        $status = $this->execute([
            'targets' => ['node-a'],
            '--username' => 'deploy',
            '--password' => true,
            '--scenario' => ['fresh'],
            '--warmups' => '0',
            '--rounds' => '1',
            '--concurrency' => '1',
            '--payload-bytes' => '1',
            '--capture' => 'off',
            '--json' => true,
        ], ['yes', 'benchmark-password-secret']);

        $display = $this->tester()->getDisplay();
        $errorOutput = $this->tester()->getErrorOutput();
        $payload = json_decode($display, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame('ssh:benchmark', $payload['command']);
        $this->assertSame('password', $payload['configuration']['auth_method']);
        $this->assertStringContainsString('node-a:22', $errorOutput);
        $this->assertStringContainsString('runs remote commands', $errorOutput);
        $this->assertStringContainsString('Run this SSH benchmark?', $errorOutput);
        $this->assertStringContainsString('SSH password', $errorOutput);
        $this->assertStringNotContainsString('benchmark-password-secret', $display);
        $this->assertStringNotContainsString('benchmark-password-secret', $errorOutput);
    }

    /**
     * Assert declining a JSON benchmark leaves stdout empty.
     */
    public function testDeclinedJsonConfirmationUsesOnlyErrorOutput(): void
    {
        $status = $this->execute($this->validInput([
            '--json' => true,
        ]), ['no']);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertSame('', $this->tester()->getDisplay());
        $this->assertStringContainsString('node-a:22', $this->tester()->getErrorOutput());
        $this->assertStringContainsString('SSH benchmark cancelled.', $this->tester()->getErrorOutput());
        $this->assertSame(0, $this->command->credentialResolutions);
    }

    /**
     * Assert warmups are excluded and capture variants remain separate.
     */
    public function testCommandMeasurementsExcludeWarmupsAndSeparateCaptureModes(): void
    {
        $this->command->configureScenario(
            targets: ['node-a', 'node-b'],
            warmups: 2,
            rounds: 3,
            captureMode: 'both',
        );

        $this->command->runConfiguredCommandScenario();
        $results = $this->command->benchmarkResults();
        $captureEnabled = count(array_filter($this->command->probeCaptures));

        $this->assertCount(20, $this->command->probeCaptures);
        $this->assertSame(10, count($this->command->probeCaptures) - $captureEnabled);
        $this->assertSame(10, $captureEnabled);
        $this->assertSame(6, $results['pooled:off']['operations']);
        $this->assertSame(6, $results['pooled:on']['operations']);
        $this->assertSame(6, $results['pooled:off']['retained_samples']);
        $this->assertSame(6, $results['pooled:on']['retained_samples']);
    }

    /**
     * Assert fan-out retains completed and failed branch evidence.
     */
    public function testFanOutRetainsBranchEvidenceBeforeRethrowingAggregateFailure(): void
    {
        $this->command->configureScenario(
            targets: ['node-a', 'node-b'],
            warmups: 0,
            rounds: 1,
            captureMode: 'off',
        );
        $this->command->failingProbeHost = 'node-b';

        try {
            $this->command->runConfiguredFanOutScenario();
            $this->fail('The fan-out failure was not surfaced.');
        } catch (ParallelExecutionException $exception) {
            $this->assertCount(1, $exception->getResults());
            $this->assertCount(1, $exception->getThrowables());
        }

        $results = $this->command->benchmarkResults();

        $this->assertSame(2, $results['fanout:off:operations']['operations']);
        $this->assertSame(1, $results['fanout:off:operations']['failures']);
        $this->assertSame(1, $results['fanout:off:batches']['operations']);
        $this->assertSame(1, $results['fanout:off:batches']['failures']);
    }

    public function testUnverifiedDownloadIsCountedAsAFailedTransfer(): void
    {
        $manager = $this->app->make(SshManager::class);
        $manager->fake();
        $this->app->make('events')->listen(FileDownloaded::class, static function (FileDownloaded $event): void {
            file_put_contents($event->localPath, 'corrupted download');
        });

        $command = new BenchmarkCommand($manager, $this->app->make('config'));
        $command->setHypervel($this->app);
        $tester = new CommandTester($command);

        try {
            $tester->execute($this->validInput(['--scenario' => ['transfer'], '--json' => true, '--force' => true]), ['capture_stderr_separately' => true]);
            $this->fail('Expected payload verification to fail.');
        } catch (ParallelExecutionException $exception) {
            $failure = array_values($exception->getThrowables())[0];
            $this->assertStringContainsString('transfer verification failed', $failure->getMessage());
        }

        $results = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['results'];
        $this->assertSame(1, $results['transfer:download']['operations']);
        $this->assertSame(1, $results['transfer:download']['failures']);
    }

    /**
     * Assert tunnel cleanup cannot replace the round-trip failure.
     */
    public function testTunnelRoundTripFailureWinsOverCloseFailure(): void
    {
        $stream = fopen(self::STREAM_SCHEME . '://stream', 'r+');

        if ($stream === false) {
            $this->fail('Unable to open the controlled SSH benchmark stream.');
        }

        $tunnel = new Tunnel(
            $stream,
            'echo.internal',
            9000,
            fn () => throw new RuntimeException('tunnel cleanup failed'),
        );
        $connection = new TestBenchmarkTunnelConnection(
            $this->app->make(SshManager::class),
            $tunnel,
        );
        $this->command->configureTunnelRound();

        try {
            $this->command->roundTripTunnelForTest($connection);
            $this->fail('The SSH benchmark round-trip failure was not surfaced.');
        } catch (SshException $exception) {
            $this->assertSame('Unable to make the SSH workload stream nonblocking.', $exception->getMessage());
            $this->assertNotSame('tunnel cleanup failed', $exception->getMessage());
            $this->assertFalse(is_resource($stream));
        }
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
            $this->execute($this->validInput(['--force' => true]));
        } finally {
            $this->assertSame(1, $this->command->cleanups);
            $this->assertSame(1, $this->command->resultDisplays);
        }
    }

    /**
     * Assert local scratch enumeration failure cannot skip pool cleanup.
     */
    public function testLocalScratchFailureStillFlushesPools(): void
    {
        $directory = ParallelTesting::tempDir('BenchmarkCommandCleanupTest');
        $filesystem = new Filesystem;
        $filesystem->deleteDirectory($directory);
        $filesystem->makeDirectory($directory, 0700, true);
        $failure = new ErrorException('scandir warning');
        FilesystemFunctions::failNext('scandir', $failure);

        $poolManager = Double::for(PoolManager::class)->strict();
        $poolManager->expects('purgeAll');
        $poolManager->expects('getSessionReservationCount')->returns(0);
        $this->app->instance(PoolManager::class, $poolManager);

        try {
            $exception = $this->command->runRealCleanup($directory);

            $this->assertNotNull($exception);
            $this->assertInstanceOf(SshException::class, $exception);
            $this->assertSame("Unable to enumerate SSH benchmark scratch directory [{$directory}].", $exception->getMessage());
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
            $this->assertStringStartsWith('Unable to create SSH benchmark scratch directory [', $exception->getMessage());
            $this->assertSame($failure, $exception->getPrevious());
        }
    }

    /**
     * Get valid benchmark input.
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
            '--scenario' => ['fresh'],
            '--warmups' => '0',
            '--rounds' => '1',
            '--concurrency' => '1',
            '--payload-bytes' => '1024',
            '--capture' => 'off',
        ], $overrides);
    }

    /**
     * Execute the benchmark command.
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
    protected function newCommand(): TestBenchmarkCommand
    {
        $command = new TestBenchmarkCommand(
            $this->app->make(SshManager::class),
            $this->app->make('config'),
        );
        $command->setHypervel($this->app);

        return $command;
    }
}

class TestBenchmarkCommand extends BenchmarkCommand
{
    public int $credentialResolutions = 0;

    public int $scratchPreparations = 0;

    /** @var list<string> */
    public array $executedScenarios = [];

    public int $resultDisplays = 0;

    public int $cleanups = 0;

    public bool $resolveRealCredential = false;

    public bool $renderRealResults = false;

    public ?Throwable $scenarioException = null;

    public ?Throwable $cleanupException = null;

    /** @var list<bool> */
    public array $probeCaptures = [];

    public ?string $failingProbeHost = null;

    /**
     * Configure one direct tunnel round without console I/O.
     */
    public function configureTunnelRound(): void
    {
        $this->echoEndpoint = ['echo.internal', 9000];
        $this->payloadBytes = 64;
    }

    /**
     * Run one direct tunnel round trip.
     */
    public function roundTripTunnelForTest(PendingConnection $connection): void
    {
        $this->roundTripTunnel($connection);
    }

    /**
     * Configure one command or fan-out scenario without console I/O.
     *
     * @param list<string> $targets
     */
    public function configureScenario(array $targets, int $warmups, int $rounds, string $captureMode): void
    {
        $this->sshTargets = array_map(
            fn (string $host): array => [
                'host' => $host,
                'port' => 22,
                'endpoint' => "{$host}:22",
            ],
            $targets,
        );
        $this->credential = new AgentCredential;
        $this->warmups = $warmups;
        $this->rounds = $rounds;
        $this->concurrency = count($targets);
        $this->captureMode = $captureMode;
        $this->results = [];
        $this->probeCaptures = [];
    }

    /**
     * Run the configured pooled command scenario.
     */
    public function runConfiguredCommandScenario(): void
    {
        $this->runCommandScenario('pooled', pooled: true);
    }

    /**
     * Run the configured fan-out scenario.
     */
    public function runConfiguredFanOutScenario(): void
    {
        $this->runFanOutScenario();
    }

    /**
     * Get recorded benchmark results.
     *
     * @return array<string, array<string, null|float|int|string>>
     */
    public function benchmarkResults(): array
    {
        return $this->results;
    }

    /**
     * Run the real cleanup path with controlled local scratch ownership.
     */
    public function runRealCleanup(string $directory): ?Throwable
    {
        $this->localScratchDirectory = $directory;

        return parent::cleanup();
    }

    /**
     * Prepare real scratch paths through the benchmark owner.
     */
    public function prepareRealScratchPaths(): void
    {
        parent::prepareScratchPaths();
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
     * Record scenario dispatch without opening network resources.
     */
    protected function runScenario(string $scenario): void
    {
        $this->executedScenarios[] = $scenario;

        if ($this->scenarioException !== null) {
            throw $this->scenarioException;
        }
    }

    /**
     * Render real JSON only when the test requests it.
     */
    protected function displayResults(): void
    {
        ++$this->resultDisplays;

        if ($this->renderRealResults) {
            parent::displayResults();
        }
    }

    /**
     * Return a controlled cleanup result.
     */
    protected function cleanup(): ?Throwable
    {
        ++$this->cleanups;

        return $this->cleanupException;
    }

    /**
     * Run a deterministic test probe.
     */
    protected function runProbe(PendingConnection $connection, bool $capture): int
    {
        $this->probeCaptures[] = $capture;

        if ($connection->host() === $this->failingProbeHost) {
            throw new RuntimeException("Probe failed for [{$connection->host()}].");
        }

        return 23;
    }
}

class TestBenchmarkTunnelConnection extends PendingConnection
{
    public function __construct(SshManager $manager, protected Tunnel $controlledTunnel)
    {
        parent::__construct($manager, 'node-a');
    }

    /**
     * Return the controlled tunnel.
     */
    public function tunnel(string $host, int $port): Tunnel
    {
        return $this->controlledTunnel;
    }
}

class RejectsBlockingModeStream
{
    public mixed $context;

    /**
     * Open the controlled stream.
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    /**
     * Reject stream blocking-mode changes.
     */
    public function stream_set_option(int $option, int $argumentOne, ?int $argumentTwo): bool
    {
        return false;
    }

    /**
     * Return stream metadata.
     *
     * @return array<string, mixed>
     */
    public function stream_stat(): array
    {
        return [];
    }
}
