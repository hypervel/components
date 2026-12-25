<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Console;

use Composer\InstalledVersions;
use Hypervel\Console\Command;
use Hypervel\Console\Prohibitable;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ParallelExecutionException;
use Hypervel\Ssh\Auth\Credential;
use Hypervel\Ssh\Command\StreamType;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Console\Concerns\InteractsWithSshTargets;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Session;
use Hypervel\Ssh\Sftp\Sftp;
use Hypervel\Ssh\SshManager;
use Hypervel\Ssh\Support\EndpointParser;
use InvalidArgumentException;
use LogicException;
use Throwable;

use function array_column;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function bin2hex;
use function class_exists;
use function constant;
use function count;
use function defined;
use function filesize;
use function filter_var;
use function hash;
use function hrtime;
use function Hypervel\Coroutine\parallel;
use function implode;
use function in_array;
use function is_dir;
use function is_file;
use function json_encode;
use function max;
use function number_format;
use function random_bytes;
use function rtrim;
use function strlen;
use function substr;
use function sys_get_temp_dir;

class BenchmarkCommand extends Command
{
    use InteractsWithSshTargets;
    use Prohibitable;

    protected const int MAX_SAMPLES = 10_000;

    protected const array DEFAULT_SCENARIOS = [
        'fresh',
        'pooled',
        'fanout',
        'transfer',
    ];

    protected const array SCENARIOS = [
        'fresh',
        'pooled',
        'fanout',
        'transfer',
        'tunnel',
    ];

    /**
     * The console command signature.
     */
    protected ?string $signature = <<<'COMMAND'
ssh:benchmark
        {targets* : SSH targets as host, host:port, or [IPv6]:port}
        {--username= : Username used by each destination}
        {--identity= : Private-key file used by every destination and bastion}
        {--key-passphrase : Prompt privately for the identity-file passphrase}
        {--agent : Authenticate through the worker SSH agent}
        {--password : Prompt privately for the login password}
        {--fingerprint=* : endpoint=SHA256 fingerprint mappings}
        {--through=* : Bastion hops as user@host:port, outermost first}
        {--group= : Optional neutral tenant or workload group key}
        {--pool=default : Named SSH pool profile}
        {--remote-dir= : Remote scratch parent directory}
        {--scenario=* : Scenario(s): fresh, pooled, fanout, transfer, tunnel}
        {--warmups=3 : Warmup rounds excluded from measurements}
        {--rounds=20 : Measured rounds per scenario}
        {--concurrency=10 : Maximum concurrent operations}
        {--payload-bytes=1048576 : Transfer and tunnel payload size}
        {--echo= : Remote echo endpoint required by tunnel}
        {--capture=off : Command capture mode: off, on, or both}
        {--json : Print the final result as JSON}
        {--force : Skip the interactive confirmation}
COMMAND;

    /**
     * The console command description.
     */
    protected string $description = 'Measure SSH connection, command, transfer, fan-out, and tunnel performance';

    protected bool $stopping = false;

    protected ?int $interruptSignal = null;

    /**
     * @var list<string>
     */
    protected array $scenarios = [];

    /** @var array<string, array{scenario: string, capture: null|string, operations: int, failures: int, bytes: int, retained_samples: int, mean_ms: null|float, min_ms: null|float, max_ms: null|float, p50_ms: null|float, p95_ms: null|float, p99_ms: null|float, ops_per_second: float, mebibytes_per_second: float}> */
    protected array $results = [];

    /**
     * @var array<string, string>
     */
    protected array $remoteScratchDirectories = [];

    /**
     * @var array<string, true>
     */
    protected array $createdRemoteScratchDirectories = [];

    protected ?string $localScratchDirectory = null;

    protected ?WorkloadPayload $payload = null;

    protected ?Credential $credential = null;

    protected int $warmups = 0;

    protected int $rounds = 0;

    protected int $concurrency = 0;

    protected int $payloadBytes = 0;

    protected string $captureMode = 'off';

    /**
     * @var null|array{0: string, 1: int}
     */
    protected ?array $echoEndpoint = null;

    public function __construct(
        protected SshManager $ssh,
        protected Repository $config,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if ($this->isProhibited()) {
            return self::FAILURE;
        }

        $this->prepareBenchmark();
        $this->ssh->doctor()->assertReady();
        $this->displaySafetySummary();

        if (! (bool) $this->option('force')) {
            $confirmed = (bool) $this->option('json')
                ? $this->getOutput()?->getErrorStyle()->confirm('Run this SSH benchmark?', false) === true
                : $this->confirm('Run this SSH benchmark?', false);

            if (! $confirmed) {
                if ((bool) $this->option('json')) {
                    $this->getOutput()?->getErrorStyle()->warning('SSH benchmark cancelled.');
                } else {
                    $this->components->warn('SSH benchmark cancelled.');
                }

                return self::FAILURE;
            }
        }

        $this->credential = $this->resolveSshCredential();
        $this->trap([SIGINT, SIGTERM], function (int $signal): void {
            $this->interruptSignal = $signal;
            $this->stopping = true;
        });

        $primaryException = null;

        try {
            $this->prepareScratchPaths();
            $this->ssh->poolManager()->purgeAll();

            foreach ($this->scenarios as $scenario) {
                if ($this->stopping) {
                    break;
                }

                $this->runScenario($scenario);
            }
        } catch (Throwable $exception) {
            $primaryException = $exception;
        }

        $cleanupException = $this->cleanup();

        if ($cleanupException !== null) {
            $primaryException = Coroutine::preferCancellation($primaryException, $cleanupException);
        }

        try {
            $this->displayResults();
        } catch (Throwable $exception) {
            $primaryException = Coroutine::preferCancellation($primaryException, $exception);
        }

        if ($primaryException !== null) {
            throw $primaryException;
        }

        return $this->interruptSignal === null ? self::SUCCESS : 128 + $this->interruptSignal;
    }

    /**
     * Validate benchmark-specific options.
     */
    protected function prepareBenchmark(): void
    {
        $this->stopping = false;
        $this->interruptSignal = null;
        $this->results = [];
        $this->remoteScratchDirectories = [];
        $this->createdRemoteScratchDirectories = [];
        $this->localScratchDirectory = null;
        $this->payload = null;
        $this->credential = null;
        $this->prepareSshTargets();

        $this->scenarios = $this->selectedScenarios();
        $this->warmups = $this->positiveIntegerOption('warmups', allowZero: true);
        $this->rounds = $this->positiveIntegerOption('rounds');
        $this->concurrency = $this->positiveIntegerOption('concurrency');
        $this->payloadBytes = $this->positiveIntegerOption('payload-bytes');
        $this->captureMode = (string) $this->option('capture');

        if (! in_array($this->captureMode, ['off', 'on', 'both'], true)) {
            throw new InvalidArgumentException('The --capture option must be off, on, or both.');
        }

        if (in_array('tunnel', $this->scenarios, true)) {
            $echo = (string) $this->option('echo');

            if ($echo === '') {
                throw new InvalidArgumentException('The tunnel benchmark requires --echo=host:port.');
            }

            $this->echoEndpoint = EndpointParser::parse($echo);
        } else {
            $this->echoEndpoint = null;
        }

        $this->validateSampleLimits();
    }

    /**
     * Run one fixed benchmark scenario.
     */
    protected function runScenario(string $scenario): void
    {
        match ($scenario) {
            'fresh' => $this->runCommandScenario('fresh', pooled: false),
            'pooled' => $this->runCommandScenario('pooled', pooled: true),
            'fanout' => $this->runFanOutScenario(),
            'transfer' => $this->runTransferScenario(),
            'tunnel' => $this->runTunnelScenario(),
            default => throw new LogicException("Unknown prepared SSH benchmark scenario [{$scenario}]."),
        };
    }

    /**
     * Run a fresh or pooled command benchmark.
     */
    protected function runCommandScenario(string $scenario, bool $pooled): void
    {
        foreach ($this->captureVariants() as $captureLabel => $capture) {
            $this->runCommandWarmups($pooled, $capture);
            $metrics = new Metrics($this->rounds * count($this->sshTargets));
            $startedAt = hrtime(true);

            try {
                for ($round = 0; $round < $this->rounds && ! $this->stopping; ++$round) {
                    foreach ($this->sshTargets as $target) {
                        if ($this->stopping) {
                            break;
                        }

                        $operationStartedAt = hrtime(true);

                        try {
                            $bytes = $this->runProbe($this->newSshConnection($target, $this->credential(), $pooled), $capture);
                            $metrics->record(hrtime(true) - $operationStartedAt, $bytes);
                        } catch (Throwable $exception) {
                            $metrics->failed(hrtime(true) - $operationStartedAt);

                            throw $exception;
                        }
                    }
                }
            } finally {
                $this->storeResult("{$scenario}:{$captureLabel}", $scenario, $captureLabel, $metrics, $startedAt);
            }
        }
    }

    /**
     * Run excluded command warmups.
     */
    protected function runCommandWarmups(bool $pooled, bool $capture): void
    {
        for ($round = 0; $round < $this->warmups && ! $this->stopping; ++$round) {
            foreach ($this->sshTargets as $target) {
                $this->runProbe($this->newSshConnection($target, $this->credential(), $pooled), $capture);
            }
        }
    }

    /**
     * Run the fan-out benchmark.
     */
    protected function runFanOutScenario(): void
    {
        foreach ($this->captureVariants() as $captureLabel => $capture) {
            for ($warmup = 0; $warmup < $this->warmups && ! $this->stopping; ++$warmup) {
                parallel($this->probeOperations($capture), $this->concurrency);
            }

            $operationMetrics = new Metrics($this->rounds * count($this->sshTargets));
            $batchMetrics = new Metrics($this->rounds);
            $scenarioStartedAt = hrtime(true);

            for ($round = 0; $round < $this->rounds && ! $this->stopping; ++$round) {
                $measurements = [];
                $operations = [];

                foreach ($this->sshTargets as $key => $target) {
                    $operations[$key] = function () use ($key, $target, $capture, &$measurements): int {
                        $startedAt = hrtime(true);
                        $bytes = 0;
                        $failed = false;

                        try {
                            return $bytes = $this->runProbe(
                                $this->newSshConnection($target, $this->credential(), pooled: true),
                                $capture,
                            );
                        } catch (Throwable $exception) {
                            $failed = true;

                            throw $exception;
                        } finally {
                            $measurements[$key] = [
                                'duration' => hrtime(true) - $startedAt,
                                'bytes' => $bytes,
                                'failed' => $failed,
                            ];
                        }
                    };
                }

                $batchStartedAt = hrtime(true);

                try {
                    parallel($operations, $this->concurrency);
                    $batchMetrics->record(hrtime(true) - $batchStartedAt);
                } catch (ParallelExecutionException $exception) {
                    $batchMetrics->failed(hrtime(true) - $batchStartedAt);
                    $this->recordBranchMeasurements($operationMetrics, $measurements);
                    $this->storeResult("fanout:{$captureLabel}:operations", 'fanout operations', $captureLabel, $operationMetrics, $scenarioStartedAt);
                    $this->storeResult("fanout:{$captureLabel}:batches", 'fanout batches', $captureLabel, $batchMetrics, $scenarioStartedAt);

                    throw $exception;
                }

                $this->recordBranchMeasurements($operationMetrics, $measurements);
            }

            $this->storeResult("fanout:{$captureLabel}:operations", 'fanout operations', $captureLabel, $operationMetrics, $scenarioStartedAt);
            $this->storeResult("fanout:{$captureLabel}:batches", 'fanout batches', $captureLabel, $batchMetrics, $scenarioStartedAt);
        }
    }

    /**
     * Run the transfer benchmark.
     */
    protected function runTransferScenario(): void
    {
        $payload = $this->workloadPayload();
        $localPayload = $this->localScratchDirectory() . '/payload.bin';
        $payload->writeFile($localPayload);
        $this->createRemoteScratchDirectories();

        for ($warmup = 0; $warmup < $this->warmups && ! $this->stopping; ++$warmup) {
            $this->runTransferRound($localPayload);
        }

        $uploadMetrics = new Metrics($this->rounds * count($this->sshTargets));
        $downloadMetrics = new Metrics($this->rounds * count($this->sshTargets));
        $scenarioStartedAt = hrtime(true);

        try {
            for ($round = 0; $round < $this->rounds && ! $this->stopping; ++$round) {
                $this->runTransferRound($localPayload, $uploadMetrics, $downloadMetrics);
            }
        } finally {
            $this->storeResult('transfer:upload', 'transfer upload', null, $uploadMetrics, $scenarioStartedAt);
            $this->storeResult('transfer:download', 'transfer download', null, $downloadMetrics, $scenarioStartedAt);
        }
    }

    /**
     * Run one parallel transfer round.
     */
    protected function runTransferRound(string $localPayload, ?Metrics $uploads = null, ?Metrics $downloads = null): void
    {
        $operations = [];

        foreach ($this->sshTargets as $key => $target) {
            $operations[$key] = function () use ($target, $localPayload, $uploads, $downloads): void {
                $connection = $this->newSshConnection($target, $this->credential(), pooled: true);
                $remotePath = $this->remoteScratchDirectories[$target['endpoint']] . '/payload-' . bin2hex(random_bytes(8));
                $localDownload = $this->localScratchDirectory() . '/download-' . bin2hex(random_bytes(8));

                $operationException = null;
                $cleanupException = null;
                $remoteUploadAttempted = false;

                try {
                    $startedAt = hrtime(true);

                    try {
                        $remoteUploadAttempted = true;
                        $bytes = $connection->upload($localPayload, $remotePath);
                        $uploads?->record(hrtime(true) - $startedAt, $bytes);
                    } catch (Throwable $exception) {
                        $uploads?->failed(hrtime(true) - $startedAt);

                        throw $exception;
                    }

                    $startedAt = hrtime(true);
                    $duration = null;
                    $bytes = 0;

                    try {
                        $bytes = $connection->download($remotePath, $localDownload);
                        $duration = hrtime(true) - $startedAt;

                        if (filesize($localDownload) !== $this->payloadBytes
                            || hash_file('sha256', $localDownload) !== $this->workloadPayload()->sha256()) {
                            throw new SshException("SSH benchmark transfer verification failed for [{$target['endpoint']}].");
                        }
                    } catch (Throwable $exception) {
                        $downloads?->failed($duration ?? hrtime(true) - $startedAt, $bytes);

                        throw $exception;
                    }

                    $downloads?->record($duration, $bytes);
                } catch (Throwable $exception) {
                    $operationException = $exception;
                } finally {
                    if (is_file($localDownload)) {
                        try {
                            unlink($localDownload);
                        } catch (Throwable $exception) {
                            $cleanupException = $exception;
                        }
                    }

                    if ($remoteUploadAttempted) {
                        try {
                            $this->deleteRemoteFile($connection, $remotePath);
                        } catch (Throwable $exception) {
                            $cleanupException = Coroutine::preferCancellation($cleanupException, $exception);
                        }
                    }
                }

                if ($cleanupException !== null) {
                    $operationException = Coroutine::preferCancellation($operationException, $cleanupException);
                }

                if ($operationException !== null) {
                    throw $operationException;
                }
            };
        }

        parallel($operations, $this->concurrency);
    }

    /**
     * Run the direct-tunnel benchmark.
     */
    protected function runTunnelScenario(): void
    {
        for ($warmup = 0; $warmup < $this->warmups && ! $this->stopping; ++$warmup) {
            $this->runTunnelRound();
        }

        $metrics = new Metrics($this->rounds * count($this->sshTargets));
        $scenarioStartedAt = hrtime(true);

        try {
            for ($round = 0; $round < $this->rounds && ! $this->stopping; ++$round) {
                $this->runTunnelRound($metrics);
            }
        } finally {
            $this->storeResult('tunnel', 'tunnel', null, $metrics, $scenarioStartedAt);
        }
    }

    /**
     * Run one parallel tunnel round.
     */
    protected function runTunnelRound(?Metrics $metrics = null): void
    {
        $operations = [];

        foreach ($this->sshTargets as $key => $target) {
            $operations[$key] = function () use ($target, $metrics): void {
                $startedAt = hrtime(true);
                try {
                    $this->roundTripTunnel($this->newSshConnection($target, $this->credential(), pooled: true));
                } catch (Throwable $exception) {
                    $metrics?->failed(hrtime(true) - $startedAt);

                    throw $exception;
                }

                $metrics?->record(hrtime(true) - $startedAt, $this->payloadBytes * 2);
            };
        }

        parallel($operations, $this->concurrency);
    }

    /**
     * Send and verify one payload through a direct tunnel.
     */
    protected function roundTripTunnel(PendingConnection $connection): void
    {
        [$host, $port] = $this->echoEndpoint
            ?? throw new SshException('The SSH benchmark echo endpoint was not prepared.');
        $tunnel = $connection->tunnel($host, $port);
        $firstException = null;

        try {
            StreamRoundTrip::run(
                $tunnel->stream(),
                $this->workloadPayload(),
                $this->config->integer('ssh.defaults.read_timeout'),
            );
        } catch (Throwable $exception) {
            $firstException = $exception;
        }

        try {
            $tunnel->close();
        } catch (Throwable $exception) {
            $firstException = Coroutine::preferCancellation($firstException, $exception);
        }

        if ($firstException !== null) {
            throw $firstException;
        }
    }

    /**
     * Build pooled probe operations for each destination.
     *
     * @return array<int, callable(): int>
     */
    protected function probeOperations(bool $capture): array
    {
        $operations = [];

        foreach ($this->sshTargets as $key => $target) {
            $operations[$key] = fn (): int => $this->runProbe(
                $this->newSshConnection($target, $this->credential(), pooled: true),
                $capture,
            );
        }

        return $operations;
    }

    /**
     * Run the bounded probe command and return streamed output bytes.
     *
     * @phpstan-impure
     */
    protected function runProbe(PendingConnection $connection, bool $capture): int
    {
        $bytes = 0;
        $result = $connection->session(function (Session $session) use ($capture, &$bytes): CommandResult {
            return $session->command('printf')
                ->args(['%s', 'hypervel-ssh-benchmark'])
                ->run(function (StreamType $stream, string $chunk) use (&$bytes): void {
                    $bytes += strlen($chunk);
                }, $capture);
        });

        if ($result->failed()) {
            throw new SshException('The SSH benchmark probe command failed.');
        }

        return $bytes;
    }

    /**
     * Create unique command-owned scratch paths.
     */
    protected function prepareScratchPaths(): void
    {
        $this->localScratchDirectory = sys_get_temp_dir() . '/hypervel-ssh-benchmark-' . bin2hex(random_bytes(12));

        // Hypervel converts filesystem warnings before false can be returned; preserve the OS reason as the previous exception.
        try {
            $created = mkdir($this->localScratchDirectory, 0700, true);
        } catch (Throwable $exception) {
            throw new SshException("Unable to create SSH benchmark scratch directory [{$this->localScratchDirectory}].", previous: $exception);
        }

        if (! $created && ! is_dir($this->localScratchDirectory)) {
            throw new SshException("Unable to create SSH benchmark scratch directory [{$this->localScratchDirectory}].");
        }

        $suffix = bin2hex(random_bytes(12));

        foreach ($this->sshTargets as $target) {
            $this->remoteScratchDirectories[$target['endpoint']] ??=
                rtrim($this->sshRemoteScratchParent(), '/') . '/hypervel-ssh-benchmark-' . $suffix . '-' . substr(hash('sha256', $target['endpoint']), 0, 12);
        }
    }

    /**
     * Create remote scratch directories through scoped SFTP handles.
     */
    protected function createRemoteScratchDirectories(): void
    {
        foreach ($this->uniqueTargets() as $target) {
            $connection = $this->newSshConnection($target, $this->credential(), pooled: true);
            $path = $this->remoteScratchDirectories[$target['endpoint']];
            $this->createdRemoteScratchDirectories[$target['endpoint']] = true;

            $connection->session(fn (Session $session) => $session->sftp(
                fn (Sftp $sftp) => $sftp->makeDirectory($path, recursive: true),
            ));
        }
    }

    /**
     * Delete one remote transfer file when it exists.
     */
    protected function deleteRemoteFile(PendingConnection $connection, string $remotePath): void
    {
        $connection->session(fn (Session $session) => $session->sftp(function (Sftp $sftp) use ($remotePath): void {
            if ($sftp->exists($remotePath)) {
                $sftp->delete($remotePath);
            }
        }));
    }

    /**
     * Clean up every command-owned resource and return the first failure.
     */
    protected function cleanup(): ?Throwable
    {
        $firstException = null;

        if ($this->credential !== null) {
            foreach ($this->uniqueTargets() as $target) {
                $path = $this->remoteScratchDirectories[$target['endpoint']] ?? null;

                if ($path === null || ! isset($this->createdRemoteScratchDirectories[$target['endpoint']])) {
                    continue;
                }

                try {
                    $connection = $this->newSshConnection($target, $this->credential, pooled: true);
                    $result = $connection->session(fn (Session $session): CommandResult => $session->command('rm')->args(['-rf', '--', $path])->run(capture: false));

                    if ($result->failed()) {
                        throw new SshException("Unable to remove SSH benchmark scratch directory [{$path}].");
                    }
                } catch (Throwable $exception) {
                    $firstException = Coroutine::preferCancellation($firstException, $exception);
                }
            }
        }

        if ($this->localScratchDirectory !== null && is_dir($this->localScratchDirectory)) {
            try {
                try {
                    $entries = scandir($this->localScratchDirectory);
                } catch (Throwable $exception) {
                    throw new SshException("Unable to enumerate SSH benchmark scratch directory [{$this->localScratchDirectory}].", previous: $exception);
                }

                if ($entries === false) {
                    throw new SshException("Unable to enumerate SSH benchmark scratch directory [{$this->localScratchDirectory}].");
                }
            } catch (Throwable $exception) {
                $firstException = Coroutine::preferCancellation($firstException, $exception);
                $entries = [];
            }

            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    try {
                        unlink($this->localScratchDirectory . '/' . $entry);
                    } catch (Throwable $exception) {
                        $firstException = Coroutine::preferCancellation($firstException, $exception);
                    }
                }
            }

            try {
                rmdir($this->localScratchDirectory);
            } catch (Throwable $exception) {
                $firstException = Coroutine::preferCancellation($firstException, $exception);
            }
        }

        try {
            $this->ssh->poolManager()->purgeAll();

            if ($this->ssh->poolManager()->getSessionReservationCount() !== 0) {
                throw new SshException('SSH benchmark cleanup left pooled session reservations active.');
            }
        } catch (Throwable $exception) {
            $firstException = Coroutine::preferCancellation($firstException, $exception);
        }

        return $firstException;
    }

    /**
     * Display the non-secret workload and confirmation warning.
     */
    protected function displaySafetySummary(): void
    {
        $summary = [
            'targets' => implode(', ', array_column($this->sshTargets, 'endpoint')),
            'bastions' => $this->sshBastions === []
                ? 'none'
                : implode(', ', array_map(fn (array $bastion): string => $bastion['username'] . '@' . $bastion['endpoint'], $this->sshBastions)),
            'scenarios' => implode(', ', $this->scenarios),
            'warmups' => $this->warmups,
            'rounds' => $this->rounds,
            'concurrency' => $this->concurrency,
            'payload bytes' => $this->payloadBytes,
            'capture' => $this->captureMode,
            'pool' => $this->sshPoolProfile(),
            'remote scratch' => $this->sshRemoteScratchParent(),
            'effects' => 'runs remote commands and may create remote files or tunnels',
        ];

        $rows = array_map(
            fn (string $name, bool|int|string $value): array => [$name, (string) $value],
            array_keys($summary),
            array_values($summary),
        );

        if ((bool) $this->option('json')) {
            $errorOutput = $this->getOutput()?->getErrorStyle();

            if ($this->getHypervel()->isProduction()) {
                $errorOutput?->warning('This SSH benchmark will run against production targets.');
            }

            $errorOutput?->table(['Setting', 'Value'], $rows);

            return;
        }

        if ($this->getHypervel()->isProduction()) {
            $this->components->warn('This SSH benchmark will run against production targets.');
        }

        $this->table(['Setting', 'Value'], $rows);
    }

    /**
     * Display human or JSON benchmark results.
     */
    protected function displayResults(): void
    {
        $payload = [
            'command' => 'ssh:benchmark',
            'interrupted' => $this->interruptSignal !== null,
            'runtime' => [
                'php' => PHP_VERSION,
                'swoole' => defined('SWOOLE_VERSION') ? (string) constant('SWOOLE_VERSION') : null,
                'hypervel' => $this->getApplication()?->getVersion(),
                'ssh_package' => class_exists(InstalledVersions::class)
                    && InstalledVersions::isInstalled('hypervel/ssh')
                    ? InstalledVersions::getPrettyVersion('hypervel/ssh')
                    : null,
                'doctor' => $this->ssh->doctor()->report(),
            ],
            'configuration' => [
                'target_count' => count($this->sshTargets),
                'bastion_count' => count($this->sshBastions),
                'auth_method' => $this->sshAuthenticationMethod(),
                'key_type' => $this->sshPrivateKey()?->type()->value,
                'encrypted_key_import' => $this->sshEncryptedKeyImport(),
                'credential_import_ms' => $this->sshCredentialImportMilliseconds(),
                'pool_profile' => $this->sshPoolProfile(),
                'transfer_buffer_size' => $this->ssh->transferBufferSize(),
                'capture' => $this->captureMode,
            ],
            'results' => $this->results,
        ];

        if ((bool) $this->option('json')) {
            $this->line(json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return;
        }

        if ($this->interruptSignal !== null) {
            $this->components->warn('Interrupted. These results cover completed operations only.');
        }

        $rows = [];

        foreach ($this->results as $result) {
            $rows[] = [
                $result['scenario'],
                $result['capture'] ?? '-',
                $result['operations'],
                $result['failures'],
                $result['retained_samples'],
                $this->formatMetric($result['mean_ms']),
                $this->formatMetric($result['min_ms']),
                $this->formatMetric($result['max_ms']),
                $this->formatMetric($result['p50_ms']),
                $this->formatMetric($result['p95_ms']),
                $this->formatMetric($result['p99_ms']),
                $this->formatMetric($result['ops_per_second']),
                $result['bytes'],
                $this->formatMetric($result['mebibytes_per_second']),
            ];
        }

        $this->table(
            ['Scenario', 'Capture', 'Ops', 'Failures', 'Samples', 'Mean ms', 'Min ms', 'Max ms', 'P50 ms', 'P95 ms', 'P99 ms', 'Ops/s', 'Bytes', 'MiB/s'],
            $rows,
        );
    }

    /**
     * Store one labeled metric result.
     */
    protected function storeResult(
        string $key,
        string $scenario,
        ?string $capture,
        Metrics $metrics,
        int $startedAt,
    ): void {
        $this->results[$key] = [
            'scenario' => $scenario,
            'capture' => $capture,
            ...$metrics->toArray(max(0.0, (hrtime(true) - $startedAt) / 1e9)),
        ];
    }

    /**
     * Record measurements collected by joined parallel branches.
     *
     * @param array<int, array{duration: int, bytes: int, failed: bool}> $measurements
     */
    protected function recordBranchMeasurements(Metrics $metrics, array $measurements): void
    {
        foreach ($measurements as $measurement) {
            if ($measurement['failed']) {
                $metrics->failed($measurement['duration'], $measurement['bytes']);
            } else {
                $metrics->record($measurement['duration'], $measurement['bytes']);
            }
        }
    }

    /**
     * Get selected and validated scenarios.
     *
     * @return list<string>
     */
    protected function selectedScenarios(): array
    {
        $scenarios = array_values(array_unique(array_map('strval', (array) $this->option('scenario'))));
        $scenarios = $scenarios === [] ? self::DEFAULT_SCENARIOS : $scenarios;

        foreach ($scenarios as $scenario) {
            if (! in_array($scenario, self::SCENARIOS, true)) {
                throw new InvalidArgumentException("Unknown SSH benchmark scenario [{$scenario}].");
            }
        }

        return $scenarios;
    }

    /**
     * Get capture labels and values.
     *
     * @return array<string, bool>
     */
    protected function captureVariants(): array
    {
        return match ($this->captureMode) {
            'off' => ['off' => false],
            'on' => ['on' => true],
            'both' => ['off' => false, 'on' => true],
            default => throw new LogicException("Unknown prepared SSH benchmark capture mode [{$this->captureMode}]."),
        };
    }

    /**
     * Validate exact benchmark sample limits.
     */
    protected function validateSampleLimits(): void
    {
        $targets = count($this->sshTargets);
        $captures = count($this->captureVariants());
        $samples = [
            'fresh' => $this->rounds * $targets * $captures,
            'pooled' => $this->rounds * $targets * $captures,
            'fanout' => $this->rounds * ($targets + 1) * $captures,
            'transfer' => $this->rounds * $targets * 2,
            'tunnel' => $this->rounds * $targets,
        ];

        foreach ($this->scenarios as $scenario) {
            if ($samples[$scenario] > self::MAX_SAMPLES) {
                throw new InvalidArgumentException("The SSH benchmark [{$scenario}] scenario would record more than " . self::MAX_SAMPLES . ' samples.');
            }
        }
    }

    /**
     * Get a positive integer option.
     */
    protected function positiveIntegerOption(string $name, bool $allowZero = false): int
    {
        $value = filter_var($this->option($name), FILTER_VALIDATE_INT);

        if ($value === false || ($allowZero ? $value < 0 : $value <= 0)) {
            $description = $allowZero ? 'non-negative integer' : 'positive integer';

            throw new InvalidArgumentException("The --{$name} option must be a {$description}.");
        }

        return $value;
    }

    /**
     * Get the invocation credential.
     */
    protected function credential(): Credential
    {
        return $this->credential
            ?? throw new SshException('The SSH benchmark credential was not prepared.');
    }

    /**
     * Get the invocation workload payload.
     */
    protected function workloadPayload(): WorkloadPayload
    {
        return $this->payload ??= new WorkloadPayload($this->payloadBytes);
    }

    /**
     * Get the local scratch directory.
     */
    protected function localScratchDirectory(): string
    {
        return $this->localScratchDirectory
            ?? throw new SshException('The SSH benchmark scratch directory was not prepared.');
    }

    /**
     * Get destination specifications without duplicate endpoints.
     *
     * @return array<string, array{host: string, port: int, endpoint: string}>
     */
    protected function uniqueTargets(): array
    {
        $targets = [];

        foreach ($this->sshTargets as $target) {
            $targets[$target['endpoint']] = $target;
        }

        return $targets;
    }

    /**
     * Format one nullable metric value.
     */
    protected function formatMetric(float|int|null $value): string
    {
        return $value === null ? '-' : number_format((float) $value, 3, '.', '');
    }

    /**
     * Get the SSH manager used by the command.
     */
    protected function sshManager(): SshManager
    {
        return $this->ssh;
    }

    /**
     * Get the configuration repository used by the command.
     */
    protected function sshConfig(): Repository
    {
        return $this->config;
    }
}
