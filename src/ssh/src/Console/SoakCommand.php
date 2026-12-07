<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Console;

use Composer\InstalledVersions;
use Hypervel\Console\Command;
use Hypervel\Console\Prohibitable;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Channel;
use Hypervel\Ssh\Auth\Credential;
use Hypervel\Ssh\Command\StreamType;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Console\Concerns\InteractsWithSshTargets;
use Hypervel\Ssh\Exceptions\OperationCancelledException;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\Exceptions\TimeoutException;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Session;
use Hypervel\Ssh\Sftp\Sftp;
use Hypervel\Ssh\SshManager;
use Hypervel\Ssh\Support\EndpointParser;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\Console\Attribute\AsCommand;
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
use function escapeshellarg;
use function filesize;
use function filter_var;
use function hash;
use function hrtime;
use function Hypervel\Coroutine\parallel;
use function implode;
use function in_array;
use function is_dir;
use function is_file;
use function is_resource;
use function json_encode;
use function max;
use function min;
use function number_format;
use function random_bytes;
use function rtrim;
use function str_contains;
use function stream_socket_client;
use function strlen;
use function substr;
use function sys_get_temp_dir;

#[AsCommand(name: 'ssh:soak')]
class SoakCommand extends Command
{
    use InteractsWithSshTargets;
    use Prohibitable;

    protected const int WINDOW_SAMPLE_LIMIT = 10_000;

    protected const array DEFAULT_SCENARIOS = [
        'commands',
        'transfers',
        'async-cancel',
    ];

    protected const array SCENARIOS = [
        'commands',
        'transfers',
        'forwarding',
        'async-cancel',
        'pool-eviction',
        'bastion-churn',
        'mixed',
    ];

    protected const array MIXED_SCENARIOS = [
        'commands',
        'transfers',
        'forwarding',
        'async-cancel',
    ];

    /**
     * The console command signature.
     */
    protected ?string $signature = <<<'COMMAND'
ssh:soak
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
        {--scenario=* : Scenario(s): commands, transfers, forwarding, async-cancel, pool-eviction, bastion-churn, mixed}
        {--duration=300 : Maximum duration per scenario in seconds}
        {--iterations= : Optional maximum completed iterations per scenario}
        {--concurrency=10 : Maximum concurrent operations}
        {--report-every=10 : Resource reporting interval in seconds}
        {--payload-bytes=1048576 : Transfer and forwarding payload size}
        {--echo= : Remote echo endpoint required by forwarding and mixed}
        {--json : Print final results as JSON}
        {--force : Skip the interactive confirmation}
COMMAND;

    /**
     * The console command description.
     */
    protected string $description = 'Run sustained SSH lifecycle and resource checks';

    protected bool $stopping = false;

    protected ?int $interruptSignal = null;

    /**
     * @var list<string>
     */
    protected array $scenarios = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    protected array $results = [];

    /**
     * @var array<string, list<array<string, mixed>>>
     */
    protected array $reports = [];

    /**
     * @var array<string, string>
     */
    protected array $remoteScratchDirectories = [];

    /**
     * @var array<string, true>
     */
    protected array $createdRemoteScratchDirectories = [];

    protected ?string $localScratchDirectory = null;

    protected ?string $localPayloadPath = null;

    protected ?WorkloadPayload $payload = null;

    protected ?Credential $credential = null;

    protected ?ResourceSnapshot $baseline = null;

    protected ?ResourceSnapshot $finalSnapshot = null;

    protected int $durationSeconds = 0;

    protected ?int $iterationLimit = null;

    protected int $concurrency = 0;

    protected int $reportEverySeconds = 0;

    protected int $payloadBytes = 0;

    protected string $runId = '';

    protected int $poolEvictionIdentities = 0;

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

        $this->prepareSoak();
        $this->ssh->doctor()->assertReady();
        $this->displaySafetySummary();

        if (! (bool) $this->option('force')) {
            $confirmed = (bool) $this->option('json')
                ? $this->getOutput()?->getErrorStyle()->confirm('Run this SSH soak test?', false) === true
                : $this->confirm('Run this SSH soak test?', false);

            if (! $confirmed) {
                if ((bool) $this->option('json')) {
                    $this->getOutput()?->getErrorStyle()->warning('SSH soak test cancelled.');
                } else {
                    $this->components->warn('SSH soak test cancelled.');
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
            $this->prepareWorkload();
            $this->warmUp();
            $this->baseline = $this->captureResources();

            foreach ($this->scenarios as $scenario) {
                if ($this->stopping) {
                    break;
                }

                $this->runScenario($scenario);
                $this->assertScenarioCoroutineBaseline($scenario);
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
     * Validate soak-specific options.
     */
    protected function prepareSoak(): void
    {
        $this->stopping = false;
        $this->interruptSignal = null;
        $this->results = [];
        $this->reports = [];
        $this->remoteScratchDirectories = [];
        $this->createdRemoteScratchDirectories = [];
        $this->localScratchDirectory = null;
        $this->localPayloadPath = null;
        $this->payload = null;
        $this->credential = null;
        $this->baseline = null;
        $this->finalSnapshot = null;
        $this->poolEvictionIdentities = 0;
        $this->runId = bin2hex(random_bytes(12));
        $this->prepareSshTargets();

        $this->scenarios = $this->selectedScenarios();
        $this->durationSeconds = $this->positiveIntegerOption('duration');
        $this->iterationLimit = $this->nullablePositiveIntegerOption('iterations');
        $this->concurrency = $this->positiveIntegerOption('concurrency');
        $this->reportEverySeconds = $this->positiveIntegerOption('report-every');
        $this->payloadBytes = $this->positiveIntegerOption('payload-bytes');

        if (in_array('forwarding', $this->scenarios, true) || in_array('mixed', $this->scenarios, true)) {
            $echo = (string) $this->option('echo');

            if ($echo === '') {
                throw new InvalidArgumentException('The forwarding and mixed SSH soak scenarios require --echo=host:port.');
            }

            $this->echoEndpoint = EndpointParser::parse($echo);
        } else {
            $this->echoEndpoint = null;
        }

        if (in_array('bastion-churn', $this->scenarios, true) && $this->sshBastions === []) {
            throw new InvalidArgumentException('The bastion-churn SSH soak scenario requires at least one --through hop.');
        }

        if (in_array('pool-eviction', $this->scenarios, true)) {
            $cap = $this->config->integer('ssh.max_pooled_sessions');

            if ($cap <= 0) {
                throw new InvalidArgumentException('The pool-eviction SSH soak scenario requires a positive ssh.max_pooled_sessions value.');
            }

            if ($this->concurrency > $cap) {
                throw new InvalidArgumentException("The pool-eviction SSH soak concurrency must not exceed the configured session cap [{$cap}].");
            }

            if ($this->iterationLimit !== null && $this->iterationLimit <= $cap) {
                throw new InvalidArgumentException('The pool-eviction SSH soak scenario requires at least ' . ($cap + 1) . ' iterations.');
            }
        }
    }

    /**
     * Run one selected scenario for its bounded duration.
     */
    protected function runScenario(string $scenario): void
    {
        if ($scenario === 'pool-eviction') {
            $this->ssh->poolManager()->purgeAll();
            $this->poolEvictionIdentities = 0;
        }

        $total = new Metrics(0);
        $window = new Metrics(self::WINDOW_SAMPLE_LIMIT);
        $startedAt = hrtime(true);
        $windowStartedAt = $startedAt;
        $deadline = $startedAt + ($this->durationSeconds * 1_000_000_000);
        $nextReportAt = $startedAt + ($this->reportEverySeconds * 1_000_000_000);
        $completed = 0;
        $batch = 0;
        $this->reports[$scenario] = [];

        while (! $this->stopping
            && hrtime(true) < $deadline
            && ($this->iterationLimit === null || $completed < $this->iterationLimit)) {
            $batchSize = $this->iterationLimit === null
                ? $this->concurrency
                : min($this->concurrency, $this->iterationLimit - $completed);
            $measurements = [];

            try {
                $this->runScenarioBatch($scenario, $completed, $batchSize, $batch, $measurements);
            } catch (Throwable $exception) {
                $this->recordMeasurements($total, $window, $measurements);
                $this->storeScenarioResult($scenario, $total, $startedAt, $completed + count($measurements));

                throw $exception;
            }

            if ($measurements === []) {
                throw new LogicException("The SSH soak scenario [{$scenario}] completed an empty batch.");
            }

            $this->recordMeasurements($total, $window, $measurements);
            $completed += count($measurements);
            ++$batch;

            if (hrtime(true) >= $nextReportAt) {
                $this->reportWindow($scenario, $window, $windowStartedAt);
                $windowStartedAt = hrtime(true);
                $nextReportAt = $windowStartedAt + ($this->reportEverySeconds * 1_000_000_000);
            }
        }

        if ($scenario === 'pool-eviction'
            && ! $this->stopping
            && $this->poolEvictionIdentities <= $this->config->integer('ssh.max_pooled_sessions')) {
            throw new SshException('The pool-eviction SSH soak scenario did not create enough distinct identities to force an eviction.');
        }

        if ($window->operations() > 0 || $this->reports[$scenario] === []) {
            $this->reportWindow($scenario, $window, $windowStartedAt);
        }

        $this->storeScenarioResult($scenario, $total, $startedAt, $completed);
    }

    /**
     * Run one bounded scenario batch.
     *
     * @param array<int, array{duration: int, bytes: int, failed: bool}> $measurements
     */
    protected function runScenarioBatch(
        string $scenario,
        int $operationOffset,
        int $batchSize,
        int $batch,
        array &$measurements,
    ): void {
        match ($scenario) {
            'commands' => $this->runCommandBatch($operationOffset, $batchSize, pooled: true, measurements: $measurements),
            'transfers' => $this->runTransferBatch($operationOffset, $batchSize, $measurements),
            'forwarding' => $this->runForwardingBatch($operationOffset, $batchSize, $measurements),
            'async-cancel' => $this->runAsyncCancellationBatch($operationOffset, $batchSize, $measurements),
            'pool-eviction' => $this->runPoolEvictionBatch($operationOffset, $batchSize, $measurements),
            'bastion-churn' => $this->runCommandBatch($operationOffset, $batchSize, pooled: false, measurements: $measurements),
            'mixed' => $this->runMixedBatch($operationOffset, $batchSize, $batch, $measurements),
            default => throw new LogicException("Unknown prepared SSH soak scenario [{$scenario}]."),
        };
    }

    /**
     * Run one bounded command batch.
     *
     * @param array<int, array{duration: int, bytes: int, failed: bool}> $measurements
     */
    protected function runCommandBatch(int $operationOffset, int $batchSize, bool $pooled, array &$measurements): void
    {
        $operations = [];

        for ($index = 0; $index < $batchSize; ++$index) {
            $key = $operationOffset + $index;
            $target = $this->targetAt($key);
            $operations[$key] = function () use ($key, $target, $pooled, &$measurements): void {
                $startedAt = hrtime(true);
                $bytes = 0;
                $failed = false;

                try {
                    $bytes = $this->runProbe($this->newSshConnection($target, $this->credential(), $pooled));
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

        parallel($operations, $batchSize);
    }

    /**
     * Run one bounded transfer batch.
     *
     * @param array<int, array{duration: int, bytes: int, failed: bool}> $measurements
     */
    protected function runTransferBatch(int $operationOffset, int $batchSize, array &$measurements): void
    {
        $operations = [];

        for ($index = 0; $index < $batchSize; ++$index) {
            $key = $operationOffset + $index;
            $target = $this->targetAt($key);
            $operations[$key] = function () use ($key, $target, &$measurements): void {
                $startedAt = hrtime(true);
                $bytes = 0;
                $failed = false;
                $operationException = null;
                $cleanupException = null;
                $connection = null;
                $remotePath = null;
                $localDownload = null;

                try {
                    $connection = $this->newSshConnection($target, $this->credential(), pooled: true);
                    $remotePath = $this->remoteScratchDirectories[$target['endpoint']] . '/payload-' . bin2hex(random_bytes(8));
                    $localDownload = $this->localScratchDirectory() . '/download-' . bin2hex(random_bytes(8));
                    $bytes += $connection->upload($this->localPayloadPath(), $remotePath);
                    $bytes += $connection->download($remotePath, $localDownload);

                    if (filesize($localDownload) !== $this->payloadBytes
                        || hash_file('sha256', $localDownload) !== $this->workloadPayload()->sha256()) {
                        throw new SshException("SSH soak transfer verification failed for [{$target['endpoint']}].");
                    }
                } catch (Throwable $exception) {
                    $failed = true;
                    $operationException = $exception;
                } finally {
                    if ($localDownload !== null && is_file($localDownload)) {
                        try {
                            unlink($localDownload);
                        } catch (Throwable $exception) {
                            $cleanupException = $exception;
                        }
                    }

                    if ($connection !== null && $remotePath !== null) {
                        try {
                            $this->deleteRemoteFile($connection, $remotePath);
                        } catch (Throwable $exception) {
                            $cleanupException = Coroutine::preferCancellation($cleanupException, $exception);
                        }
                    }

                    if ($cleanupException !== null) {
                        $failed = true;
                    }

                    $measurements[$key] = [
                        'duration' => hrtime(true) - $startedAt,
                        'bytes' => $bytes,
                        'failed' => $failed,
                    ];
                }

                if ($cleanupException !== null) {
                    $operationException = Coroutine::preferCancellation($operationException, $cleanupException);
                }

                if ($operationException !== null) {
                    throw $operationException;
                }
            };
        }

        parallel($operations, $batchSize);
    }

    /**
     * Run one bounded local-forwarding batch.
     *
     * @param array<int, array{duration: int, bytes: int, failed: bool}> $measurements
     */
    protected function runForwardingBatch(int $operationOffset, int $batchSize, array &$measurements): void
    {
        [$host, $port] = $this->echoEndpoint
            ?? throw new SshException('The SSH soak echo endpoint was not prepared.');
        $operations = [];

        for ($index = 0; $index < $batchSize; ++$index) {
            $key = $operationOffset + $index;
            $target = $this->targetAt($key);
            $operations[$key] = function () use ($key, $target, $host, $port, &$measurements): void {
                $startedAt = hrtime(true);
                $failed = false;
                $forward = null;
                $client = null;
                $operationException = null;
                $cleanupException = null;

                try {
                    $forward = $this->newSshConnection($target, $this->credential(), pooled: true)
                        ->forwardLocal('127.0.0.1:0', EndpointParser::format($host, $port));
                    $forward->start();

                    // PHP warns before returning false for a failed socket connection.
                    $client = @stream_socket_client(
                        'tcp://' . $forward->address(),
                        $errorCode,
                        $errorMessage,
                        $this->config->float('ssh.defaults.connect_timeout'),
                    );

                    if (! is_resource($client)) {
                        throw new SshException("Unable to connect to SSH soak local forward: {$errorMessage} ({$errorCode}).");
                    }

                    StreamRoundTrip::run(
                        $client,
                        $this->workloadPayload(),
                        $this->config->integer('ssh.defaults.read_timeout'),
                    );
                } catch (Throwable $exception) {
                    $failed = true;
                    $operationException = $exception;
                }

                if (is_resource($client)) {
                    try {
                        fclose($client);
                    } catch (Throwable $exception) {
                        $cleanupException = $exception;
                    }
                }

                if ($forward !== null) {
                    try {
                        $forward->stop();
                    } catch (Throwable $exception) {
                        $cleanupException = Coroutine::preferCancellation($cleanupException, $exception);
                    }
                }

                if ($cleanupException !== null) {
                    $failed = true;
                }

                $measurements[$key] = [
                    'duration' => hrtime(true) - $startedAt,
                    'bytes' => $failed ? 0 : $this->payloadBytes * 2,
                    'failed' => $failed,
                ];

                if ($cleanupException !== null) {
                    $operationException = Coroutine::preferCancellation($operationException, $cleanupException);
                }

                if ($operationException !== null) {
                    throw $operationException;
                }
            };
        }

        parallel($operations, $batchSize);
    }

    /**
     * Run one bounded async-cancellation batch.
     *
     * @param array<int, array{duration: int, bytes: int, failed: bool}> $measurements
     */
    protected function runAsyncCancellationBatch(int $operationOffset, int $batchSize, array &$measurements): void
    {
        $group = ($this->sshGroup ?? 'ssh-soak') . ':async-cancel:' . $this->runId . ':' . $operationOffset;
        $handles = [];
        $readiness = new Channel(1);
        $readinessPublished = false;
        $startedAt = [];
        $markers = [];
        $buffers = [];
        $ready = [];
        $firstException = null;
        $readinessTimedOut = false;

        try {
            for ($index = 0; $index < $batchSize; ++$index) {
                $key = $operationOffset + $index;
                $target = $this->targetAt($key);
                $marker = 'hypervel-ssh-ready-' . bin2hex(random_bytes(8));
                $markers[$key] = $marker;
                $buffers[$key] = '';
                $ready[$key] = false;
                $startedAt[$key] = (int) hrtime(true);
                // A silent child can be reparented under sshd when channel closure ends its shell.
                $command = 'printf %s ' . escapeshellarg($marker) . '; while printf .; do sleep 0.1; done';
                try {
                    $handles[$key] = $this->newSshConnection($target, $this->credential(), pooled: true, group: $group)
                        ->runAsync($command, function (StreamType $stream, string $chunk) use ($key, $marker, $readiness, &$buffers, &$ready, &$readinessPublished): void {
                            if ($stream !== StreamType::Stdout || $ready[$key]) {
                                return;
                            }

                            $buffers[$key] = substr($buffers[$key] . $chunk, -2 * strlen($marker));

                            if (str_contains($buffers[$key], $marker)) {
                                $ready[$key] = true;

                                // Only one callback may fill this latch because a second non-positive-timeout push blocks indefinitely.
                                if (! $readinessPublished) {
                                    $readinessPublished = true;
                                    $readiness->push(true);
                                }
                            }
                        }, capture: false);
                } catch (Throwable $exception) {
                    $measurements[$key] = [
                        'duration' => $this->elapsedNanoseconds($startedAt[$key]),
                        'bytes' => 0,
                        'failed' => true,
                    ];

                    throw $exception;
                }
            }

            $readinessTimedOut = $readiness->pop((float) $this->config->integer('ssh.defaults.read_timeout')) === false;
        } catch (Throwable $exception) {
            $firstException = $exception;
        } finally {
            // Cancel every handle before waiting so running operations release pool capacity independently of drain order.
            $this->ssh->cancelLocalGroup($group);

            foreach ($handles as $key => $handle) {
                $markerBytes = $ready[$key] ? strlen($markers[$key]) : 0;

                try {
                    $handle->wait();
                    $measurements[$key] = [
                        'duration' => $this->elapsedNanoseconds($startedAt[$key]),
                        'bytes' => $markerBytes,
                        'failed' => true,
                    ];
                    $firstException ??= new SshException("The SSH soak async operation [{$handle->id()}] completed instead of being cancelled.");
                } catch (OperationCancelledException) {
                    $measurements[$key] = [
                        'duration' => $this->elapsedNanoseconds($startedAt[$key]),
                        'bytes' => $markerBytes,
                        'failed' => false,
                    ];
                } catch (Throwable $exception) {
                    $measurements[$key] = [
                        'duration' => $this->elapsedNanoseconds($startedAt[$key]),
                        'bytes' => $markerBytes,
                        'failed' => true,
                    ];
                    $firstException = Coroutine::preferCancellation($firstException, $exception);
                }
            }

            $readiness->close();
        }

        if ($readinessTimedOut && $firstException === null) {
            $firstException = new TimeoutException('The SSH soak async-cancellation batch did not publish a ready marker.');
        }

        if ($firstException !== null) {
            throw $firstException;
        }
    }

    /**
     * Run one bounded pool-eviction batch.
     *
     * @param array<int, array{duration: int, bytes: int, failed: bool}> $measurements
     */
    protected function runPoolEvictionBatch(int $operationOffset, int $batchSize, array &$measurements): void
    {
        $operations = [];

        for ($index = 0; $index < $batchSize; ++$index) {
            $key = $operationOffset + $index;
            $target = $this->targetAt($key);
            $group = ($this->sshGroup ?? 'ssh-soak') . ':pool-eviction:' . $this->runId . ':' . $key;
            $operations[$key] = function () use ($key, $target, $group, &$measurements): void {
                $startedAt = hrtime(true);
                $bytes = 0;
                $failed = false;

                try {
                    $bytes = $this->runProbe($this->newSshConnection($target, $this->credential(), pooled: true, group: $group));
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

        parallel($operations, $batchSize);
        $this->poolEvictionIdentities += count($measurements);
        $cap = $this->config->integer('ssh.max_pooled_sessions');

        if ($this->ssh->poolManager()->getSessionReservationCount() > $cap) {
            throw new SshException("The SSH soak exceeded the configured pooled session cap [{$cap}].");
        }
    }

    /**
     * Run one deterministic mixed batch.
     *
     * @param array<int, array{duration: int, bytes: int, failed: bool}> $measurements
     */
    protected function runMixedBatch(int $operationOffset, int $batchSize, int $batch, array &$measurements): void
    {
        match (self::MIXED_SCENARIOS[$batch % count(self::MIXED_SCENARIOS)]) {
            'commands' => $this->runCommandBatch($operationOffset, $batchSize, pooled: true, measurements: $measurements),
            'transfers' => $this->runTransferBatch($operationOffset, $batchSize, $measurements),
            'forwarding' => $this->runForwardingBatch($operationOffset, $batchSize, $measurements),
            'async-cancel' => $this->runAsyncCancellationBatch($operationOffset, $batchSize, $measurements),
        };
    }

    /**
     * Run a bounded capture-free command and return streamed output bytes.
     *
     * @phpstan-impure
     */
    protected function runProbe(PendingConnection $connection): int
    {
        $bytes = 0;
        $result = $connection->session(function (Session $session) use (&$bytes): CommandResult {
            return $session->command('printf')
                ->args(['%s', 'hypervel-ssh-soak'])
                ->run(function (StreamType $stream, string $chunk) use (&$bytes): void {
                    $bytes += strlen($chunk);
                }, capture: false);
        });

        if ($result->failed()) {
            throw new SshException('The SSH soak probe command failed.');
        }

        return $bytes;
    }

    /**
     * Create unique command-owned scratch paths.
     */
    protected function prepareScratchPaths(): void
    {
        $this->localScratchDirectory = sys_get_temp_dir() . '/hypervel-ssh-soak-' . $this->runId;

        // Hypervel converts filesystem warnings before false can be returned; preserve the OS reason as the previous exception.
        try {
            $created = mkdir($this->localScratchDirectory, 0700, true);
        } catch (Throwable $exception) {
            throw new SshException(
                "Unable to create SSH soak scratch directory [{$this->localScratchDirectory}].",
                previous: $exception,
            );
        }

        if (! $created && ! is_dir($this->localScratchDirectory)) {
            throw new SshException("Unable to create SSH soak scratch directory [{$this->localScratchDirectory}].");
        }

        foreach ($this->sshTargets as $target) {
            $this->remoteScratchDirectories[$target['endpoint']] ??=
                rtrim($this->sshRemoteScratchParent(), '/') . '/hypervel-ssh-soak-' . $this->runId . '-' . substr(hash('sha256', $target['endpoint']), 0, 12);
        }
    }

    /**
     * Create fixed payloads and any required remote scratch directories.
     */
    protected function prepareWorkload(): void
    {
        $this->localPayloadPath = $this->localScratchDirectory() . '/payload.bin';
        $this->workloadPayload()->writeFile($this->localPayloadPath);

        if (in_array('transfers', $this->scenarios, true) || in_array('mixed', $this->scenarios, true)) {
            $this->createRemoteScratchDirectories();
        }
    }

    /**
     * Warm one bounded pooled operation before capturing the resource baseline.
     */
    protected function warmUp(): void
    {
        $this->runProbe($this->newSshConnection($this->sshTargets[0], $this->credential(), pooled: true));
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
        $this->stopping = true;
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
                        throw new SshException("Unable to remove SSH soak scratch directory [{$path}].");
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
                    throw new SshException(
                        "Unable to enumerate SSH soak scratch directory [{$this->localScratchDirectory}].",
                        previous: $exception,
                    );
                }

                if ($entries === false) {
                    throw new SshException("Unable to enumerate SSH soak scratch directory [{$this->localScratchDirectory}].");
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
            $this->finalSnapshot = $this->captureResources();

            if ($this->finalSnapshot->sessionReservations !== 0) {
                throw new SshException('SSH soak cleanup left pooled session reservations active.');
            }

            if ($this->baseline !== null && $this->finalSnapshot->coroutines !== $this->baseline->coroutines) {
                throw new SshException(
                    "SSH soak cleanup left [{$this->finalSnapshot->coroutines}] coroutines active; expected [{$this->baseline->coroutines}]."
                );
            }
        } catch (Throwable $exception) {
            $firstException = Coroutine::preferCancellation($firstException, $exception);
        }

        return $firstException;
    }

    /**
     * Report one bounded metric and resource window.
     */
    protected function reportWindow(string $scenario, Metrics $window, int $startedAt): void
    {
        $elapsedSeconds = max(0.0, (hrtime(true) - $startedAt) / 1e9);
        $report = [
            'elapsed_seconds' => $elapsedSeconds,
            'metrics' => $window->toArray($elapsedSeconds),
            'resources' => $this->captureResources()->toArray(),
        ];
        $this->reports[$scenario][] = $report;

        if (! (bool) $this->option('json')) {
            $metrics = $report['metrics'];
            $resources = $report['resources'];
            $this->table(
                ['Scenario', 'Ops', 'Failures', 'Samples', 'P50 ms', 'P95 ms', 'P99 ms', 'Ops/s', 'MiB/s', 'Heap', 'RSS', 'FDs', 'Coroutines', 'Session reservations'],
                [[
                    $scenario,
                    $metrics['operations'],
                    $metrics['failures'],
                    $metrics['retained_samples'],
                    $this->formatMetric($metrics['p50_ms']),
                    $this->formatMetric($metrics['p95_ms']),
                    $this->formatMetric($metrics['p99_ms']),
                    $this->formatMetric($metrics['ops_per_second']),
                    $this->formatMetric($metrics['mebibytes_per_second']),
                    $resources['heap_bytes'],
                    $resources['resident_bytes'] ?? '-',
                    $resources['open_file_descriptors'] ?? '-',
                    $resources['coroutines'],
                    $resources['session_reservations'],
                ]],
            );
        }

        $window->reset();
    }

    /**
     * Store one scenario's streaming totals and final resources.
     */
    protected function storeScenarioResult(string $scenario, Metrics $total, int $startedAt, int $completed): void
    {
        $elapsedSeconds = max(0.0, (hrtime(true) - $startedAt) / 1e9);
        $this->results[$scenario] = [
            'iterations' => $completed,
            'elapsed_seconds' => $elapsedSeconds,
            'totals' => $total->toArray($elapsedSeconds),
            'reports' => $this->reports[$scenario] ?? [],
            'final_resources' => $this->captureResources()->toArray(),
        ];
    }

    /**
     * Record joined branch measurements in bounded window and streaming totals.
     *
     * @param array<int, array{duration: int, bytes: int, failed: bool}> $measurements
     */
    protected function recordMeasurements(Metrics $total, Metrics $window, array $measurements): void
    {
        foreach ($measurements as $measurement) {
            if ($measurement['failed']) {
                $total->failed($measurement['duration'], $measurement['bytes']);
                $window->failed($measurement['duration'], $measurement['bytes']);
            } else {
                $total->record($measurement['duration'], $measurement['bytes']);
                $window->record($measurement['duration'], $measurement['bytes']);
            }
        }
    }

    /**
     * Require every joined scenario to restore the post-warmup coroutine count.
     */
    protected function assertScenarioCoroutineBaseline(string $scenario): void
    {
        $baseline = $this->baseline
            ?? throw new LogicException('The SSH soak resource baseline was not prepared.');
        $current = $this->captureResources();

        if ($current->coroutines !== $baseline->coroutines) {
            throw new SshException(
                "The SSH soak scenario [{$scenario}] left [{$current->coroutines}] coroutines active; expected [{$baseline->coroutines}]."
            );
        }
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
            'duration per scenario' => $this->durationSeconds,
            'iteration limit per scenario' => $this->iterationLimit ?? 'none',
            'approximate workload seconds' => $this->durationSeconds * count($this->scenarios),
            'concurrency' => $this->concurrency,
            'report every seconds' => $this->reportEverySeconds,
            'payload bytes' => $this->payloadBytes,
            'pool' => $this->sshPoolProfile(),
            'remote scratch' => $this->sshRemoteScratchParent(),
            'effects' => 'runs sustained remote commands and may create remote files, forwards, cancellations, or pool churn',
        ];

        $rows = array_map(
            fn (string $name, bool|int|string $value): array => [$name, (string) $value],
            array_keys($summary),
            array_values($summary),
        );

        if ((bool) $this->option('json')) {
            $errorOutput = $this->getOutput()?->getErrorStyle();

            if ($this->getHypervel()->isProduction()) {
                $errorOutput?->warning('This SSH soak test will run against production targets.');
            }

            $errorOutput?->table(['Setting', 'Value'], $rows);

            return;
        }

        if ($this->getHypervel()->isProduction()) {
            $this->components->warn('This SSH soak test will run against production targets.');
        }

        $this->table(['Setting', 'Value'], $rows);
    }

    /**
     * Display human or JSON soak results after cleanup invariants pass.
     */
    protected function displayResults(): void
    {
        $payload = [
            'command' => 'ssh:soak',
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
                'duration_per_scenario_seconds' => $this->durationSeconds,
                'iteration_limit_per_scenario' => $this->iterationLimit,
                'concurrency' => $this->concurrency,
                'payload_bytes' => $this->payloadBytes,
            ],
            'baseline_resources' => $this->baseline?->toArray(),
            'final_resources' => $this->finalSnapshot?->toArray(),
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

        foreach ($this->results as $scenario => $result) {
            $totals = $result['totals'];
            $rows[] = [
                $scenario,
                $result['iterations'],
                $this->formatMetric($result['elapsed_seconds']),
                $totals['operations'],
                $totals['failures'],
                $this->formatMetric($totals['mean_ms']),
                $this->formatMetric($totals['ops_per_second']),
                $totals['bytes'],
                $this->formatMetric($totals['mebibytes_per_second']),
            ];
        }

        $this->table(
            ['Scenario', 'Iterations', 'Seconds', 'Ops', 'Failures', 'Mean ms', 'Ops/s', 'Bytes', 'MiB/s'],
            $rows,
        );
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
                throw new InvalidArgumentException("Unknown SSH soak scenario [{$scenario}].");
            }
        }

        return $scenarios;
    }

    /**
     * Get a positive integer option.
     */
    protected function positiveIntegerOption(string $name): int
    {
        $value = filter_var($this->option($name), FILTER_VALIDATE_INT);

        if ($value === false || $value <= 0) {
            throw new InvalidArgumentException("The --{$name} option must be a positive integer.");
        }

        return $value;
    }

    /**
     * Get an optional positive integer option.
     */
    protected function nullablePositiveIntegerOption(string $name): ?int
    {
        if ($this->option($name) === null) {
            return null;
        }

        return $this->positiveIntegerOption($name);
    }

    /**
     * Get the invocation credential.
     */
    protected function credential(): Credential
    {
        return $this->credential
            ?? throw new SshException('The SSH soak credential was not prepared.');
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
            ?? throw new SshException('The SSH soak scratch directory was not prepared.');
    }

    /**
     * Get the local payload path.
     */
    protected function localPayloadPath(): string
    {
        return $this->localPayloadPath
            ?? throw new SshException('The SSH soak payload file was not prepared.');
    }

    /**
     * Get one destination specification by round-robin operation index.
     *
     * @return array{host: string, port: int, endpoint: string}
     */
    protected function targetAt(int $operation): array
    {
        return $this->sshTargets[$operation % count($this->sshTargets)];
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
     * Capture current command process and SSH resources.
     */
    protected function captureResources(): ResourceSnapshot
    {
        return ResourceSnapshot::capture($this->ssh->poolManager());
    }

    /**
     * Format one nullable metric value.
     */
    protected function formatMetric(float|int|null $value): string
    {
        return $value === null ? '-' : number_format((float) $value, 3, '.', '');
    }

    /**
     * Get elapsed monotonic nanoseconds.
     */
    protected function elapsedNanoseconds(int $startedAt): int
    {
        return (int) (hrtime(true) - $startedAt);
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
