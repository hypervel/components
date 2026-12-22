<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Rsync;

use ErrorException;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Process\InvokedProcess;
use Hypervel\Contracts\Process\ProcessResult;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Process\Factory as ProcessFactory;
use Hypervel\Ssh\Algorithms\SshAlgorithms;
use Hypervel\Ssh\Auth\PasswordCredential;
use Hypervel\Ssh\Auth\PrivateKeyCredential;
use Hypervel\Ssh\Concurrency\ConnectionGovernor;
use Hypervel\Ssh\Events\RsyncExecuted;
use Hypervel\Ssh\Events\RsyncFailed;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\HostKey\HostKeyPolicy;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Support\DispatchesSshEvents;
use Hypervel\Ssh\Testing\SshFake;
use Throwable;

use function addcslashes;
use function array_filter;
use function array_map;
use function array_pad;
use function array_values;
use function ceil;
use function dirname;
use function explode;
use function filter_var;
use function fwrite;
use function hrtime;
use function implode;
use function is_dir;
use function is_file;
use function is_resource;
use function is_string;
use function is_writable;
use function realpath;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpbrk;
use function substr;
use function sys_get_temp_dir;

class Rsync
{
    use DispatchesSshEvents;

    protected bool $archive = false;

    protected bool $delete = false;

    protected bool $partial = false;

    protected bool $compress = false;

    protected ?int $timeout = null;

    protected bool $runsForever = false;

    protected ?string $knownHostsFile = null;

    /**
     * @var array<int, string>
     */
    protected array $excludes = [];

    public function __construct(
        protected PendingConnection $connection,
        protected ProcessFactory $process,
        protected ConnectionGovernor $governor,
        protected Repository $config,
        Dispatcher $events,
        protected string $source,
        protected string $destination,
        protected ?SshFake $fake = null,
    ) {
        $this->setEventDispatcher($events);
    }

    /**
     * Enable archive mode.
     */
    public function archive(bool $archive = true): static
    {
        $this->archive = $archive;

        return $this;
    }

    /**
     * Delete extraneous destination files.
     */
    public function delete(bool $delete = true): static
    {
        $this->delete = $delete;

        return $this;
    }

    /**
     * Keep partial files for resumable transfers.
     */
    public function partial(bool $partial = true): static
    {
        $this->partial = $partial;

        return $this;
    }

    /**
     * Compress file data during the transfer.
     */
    public function compress(bool $compress = true): static
    {
        $this->compress = $compress;

        return $this;
    }

    /**
     * Exclude a path pattern.
     */
    public function exclude(string $pattern): static
    {
        $this->excludes[] = $pattern;

        return $this;
    }

    /**
     * Set the maximum rsync runtime in seconds.
     */
    public function timeout(int $seconds): static
    {
        if ($seconds <= 0) {
            throw new SshException('The rsync timeout must be positive.');
        }

        $this->timeout = $seconds;
        $this->runsForever = false;

        return $this;
    }

    /**
     * Allow rsync to run without a process timeout.
     */
    public function forever(): static
    {
        $this->timeout = null;
        $this->runsForever = true;

        return $this;
    }

    /**
     * Use an application-managed OpenSSH known-hosts file.
     */
    public function knownHostsFile(string $path): static
    {
        if ($path === '') {
            throw new SshException('The rsync known-hosts file path must not be empty.');
        }

        $this->knownHostsFile = $path;

        return $this;
    }

    /**
     * Run rsync through the Process package.
     */
    public function run(): ProcessResult
    {
        if ($this->fake !== null) {
            return $this->fake->recordRsync($this->connection, $this);
        }

        $startedAt = $this->monotonicSeconds();
        $hostKeyOptions = null;
        $lease = null;
        /** @var null|InvokedProcess $invokedProcess */
        $invokedProcess = null;
        $tempKeyPath = null;
        $result = null;
        $firstException = null;

        try {
            $this->assertSupportedConnection();
            $hostKeyOptions = $this->hostKeyOptions();

            $limits = $this->governor->resolveLimits($this->connection);
            $this->governor->gateRate($this->connection->getGroup(), $limits);
            $lease = $this->governor->acquire($this->connection, $limits);

            $tempKeyPath = $this->writeTemporaryKey();
            $pendingProcess = $this->process->newPendingProcess();

            if ($this->runsForever) {
                $pendingProcess->forever();
            } else {
                $timeout = $this->timeout ?? $this->config->integer('ssh.rsync.timeout');

                if ($timeout <= 0) {
                    throw new SshException('Configuration value for key [ssh.rsync.timeout] must be positive.');
                }

                $pendingProcess->timeout($timeout);
            }

            $command = $this->buildCommand($tempKeyPath, $hostKeyOptions);
            if ($lease->hasLeases()) {
                $interval = $this->governor->leaseRefreshInterval();
                $lease->ensureRemaining($interval);
                $lease->startRefreshing($interval, static function () use (&$invokedProcess): void {
                    $invokedProcess?->stop(0);
                });
                $lease->ensureActive();
            }

            $invokedProcess = $pendingProcess->start($command);
            // A renewal can fail while start() is still obtaining the process handle.
            $lease->ensureActive();

            $result = $invokedProcess->wait();
        } catch (Throwable $exception) {
            $firstException = $exception;

            if ($invokedProcess !== null) {
                try {
                    $invokedProcess->stop(0);
                } catch (Throwable $cleanupException) {
                    $firstException = Coroutine::preferCancellation($firstException, $cleanupException);
                }
            }
        } finally {
            if ($lease !== null) {
                try {
                    $lease->release();
                } catch (Throwable $exception) {
                    $firstException = Coroutine::preferCancellation($firstException, $exception);
                }
            }

            if ($tempKeyPath !== null) {
                try {
                    $this->removeTemporaryKey($tempKeyPath);
                } catch (Throwable $exception) {
                    $firstException = Coroutine::preferCancellation($firstException, $exception);
                }
            }
        }

        if ($firstException !== null) {
            try {
                throw $firstException;
            } finally {
                $this->dispatchRsyncFailed($firstException, $startedAt);
            }
        }

        /** @var ProcessResult $result */
        if ($result->failed()) {
            $this->dispatchRsyncFailed(
                new SshException("The rsync operation failed with exit code [{$result->exitCode()}]."),
                $startedAt,
            );
        } else {
            $this->dispatchIfListening(RsyncExecuted::class, fn () => new RsyncExecuted(
                operationId: $this->connection->getOperationId(),
                target: $this->connection->targetIdentity(),
                source: $this->source,
                destination: $this->destination,
                exitCode: $result->exitCode(),
                durationMs: $this->durationMs($startedAt),
                correlationId: $this->connection->getCorrelationId(),
            ));
        }

        return $result;
    }

    /**
     * Build the rsync command array.
     *
     * @return array<int, string>
     */
    public function command(?string $identityFile = null): array
    {
        $this->assertSupportedConnection();

        return $this->buildCommand($identityFile, $this->hostKeyOptions());
    }

    /**
     * Assert the connection can be represented by the OpenSSH rsync transport.
     */
    protected function assertSupportedConnection(): void
    {
        $host = $this->connection->host();
        if (str_starts_with($host, '-') || strpbrk($host, '/@') !== false) {
            throw new SshException('An rsync SSH target must contain a single hostname or IPv6 address.');
        }

        if (strpbrk($host, ':[]') !== false) {
            $address = str_starts_with($host, '[') && str_ends_with($host, ']') ? substr($host, 1, -1) : $host;
            [$ip, $zone] = array_pad(explode('%', $address, 2), 2, null);
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false
                || ($zone !== null && ($zone === '' || strpbrk($zone, '[]:') !== false))) {
                throw new SshException('The rsync SSH target contains an invalid IPv6 address.');
            }
        }

        if (strpbrk($this->connection->username() ?? '', ':/[]') !== false) {
            throw new SshException('The SSH username contains a delimiter in the rsync destination.');
        }

        if ($this->connection->bastions() !== []) {
            throw new SshException('rsync does not support SSH bastions. Use SFTP sync for bastion-routed transfers.');
        }

        if ($this->connection->credential() instanceof PasswordCredential) {
            throw new SshException('rsync does not support password authentication. Use a private key, the worker SSH agent, or SFTP sync.');
        }
    }

    /**
     * Build a validated rsync command array.
     *
     * @param array<int, string> $hostKeyOptions
     * @return array<int, string>
     */
    protected function buildCommand(?string $identityFile, array $hostKeyOptions): array
    {
        $binary = $this->config->string('ssh.rsync.binary');

        if ($binary === '') {
            throw new SshException('Configuration value for key [ssh.rsync.binary] must not be empty.');
        }

        $command = [$binary];

        foreach ($this->flags() as $flag) {
            $command[] = $flag;
        }

        foreach ($this->excludes as $exclude) {
            $command[] = '--exclude';
            $command[] = $exclude;
        }

        $command[] = '--secluded-args';
        $command[] = '-e';
        $command[] = $this->sshCommand($identityFile, $hostKeyOptions);
        $command[] = '--';
        // A colon before the first slash is rsync's remote-host separator.
        $command[] = str_contains(explode('/', $this->source, 2)[0], ':') ? './' . $this->source : $this->source;
        $command[] = $this->remoteDestination();

        return $command;
    }

    /**
     * Get the local rsync source.
     */
    public function source(): string
    {
        return $this->source;
    }

    /**
     * Get the remote rsync destination.
     */
    public function destination(): string
    {
        return $this->destination;
    }

    /**
     * Determine if archive mode is enabled.
     */
    public function archiveEnabled(): bool
    {
        return $this->archive;
    }

    /**
     * Determine if delete mode is enabled.
     */
    public function deleteEnabled(): bool
    {
        return $this->delete;
    }

    /**
     * Determine if partial transfer mode is enabled.
     */
    public function partialEnabled(): bool
    {
        return $this->partial;
    }

    /**
     * Determine if compression is enabled.
     */
    public function compressionEnabled(): bool
    {
        return $this->compress;
    }

    /**
     * Get excluded path patterns.
     *
     * @return array<int, string>
     */
    public function excludes(): array
    {
        return $this->excludes;
    }

    /**
     * Build rsync flags.
     *
     * @return array<int, string>
     */
    protected function flags(): array
    {
        return array_values(array_filter([
            $this->archive ? '--archive' : null,
            $this->delete ? '--delete' : null,
            $this->partial ? '--partial' : null,
            $this->compress ? '--compress' : null,
        ]));
    }

    /**
     * Build the ssh transport command.
     *
     * @param array<int, string> $hostKeyOptions
     */
    protected function sshCommand(?string $identityFile, array $hostKeyOptions): string
    {
        $connectTimeout = $this->connection->getConnectTimeout()
            ?? $this->config->float('ssh.defaults.connect_timeout');

        $parts = [
            'ssh',
            '-p',
            (string) $this->connection->getPort(),
            '-o',
            'BatchMode=yes',
            '-o',
            'ConnectTimeout=' . (int) ceil($connectTimeout),
        ];

        if ($identityFile !== null) {
            $parts[] = '-i';
            $parts[] = $identityFile;
            $parts[] = '-o';
            $parts[] = 'IdentitiesOnly=yes';
        }

        foreach ([...$hostKeyOptions, ...$this->algorithmOptions()] as $option) {
            $parts[] = '-o';
            $parts[] = $option;
        }

        return implode(' ', array_map(static fn (string $part): string => "'" . str_replace("'", "''", $part) . "'", $parts));
    }

    /**
     * Build OpenSSH host-key options for rsync.
     *
     * @return array<int, string>
     */
    protected function hostKeyOptions(): array
    {
        if ($this->connection->hostKeyVerifier() !== null || $this->connection->hostKeyFingerprint() !== null) {
            throw new SshException('rsync cannot enforce custom or pinned SSH host-key verification from a SHA256 fingerprint. Use SFTP sync or explicitly disable host-key verification for this rsync operation.');
        }

        $policy = $this->connection->hostKeyPolicy()
            ?? $this->config->enum('ssh.host_key.policy', HostKeyPolicy::class);

        $knownHostsFile = $this->effectiveKnownHostsFile();
        if ($knownHostsFile !== null) {
            $knownHostsFile = '"' . addcslashes($knownHostsFile, '"\\') . '"';
        }

        return match ($policy) {
            HostKeyPolicy::Strict => $knownHostsFile === null
                ? throw new SshException('rsync strict host-key verification requires an explicit application-managed OpenSSH known-hosts file.')
                : ['StrictHostKeyChecking=yes', 'UserKnownHostsFile=' . $knownHostsFile],
            HostKeyPolicy::AcceptNew => $knownHostsFile === null
                ? throw new SshException('rsync accept-new host-key verification requires an explicit application-managed OpenSSH known-hosts file.')
                : ['StrictHostKeyChecking=accept-new', 'UserKnownHostsFile=' . $knownHostsFile],
            HostKeyPolicy::None => ['StrictHostKeyChecking=no', 'UserKnownHostsFile=/dev/null'],
        };
    }

    /**
     * Get the configured application-managed OpenSSH known-hosts file.
     */
    protected function effectiveKnownHostsFile(): ?string
    {
        $path = $this->knownHostsFile ?? $this->config->nullableString('ssh.rsync.known_hosts_file', null);

        if ($path === null) {
            return null;
        }

        if ($path === '') {
            throw new SshException('Configuration value for key [ssh.rsync.known_hosts_file] must be a nonempty string or null.');
        }

        return $path;
    }

    /**
     * Build OpenSSH algorithm options for rsync.
     *
     * @return array<int, string>
     */
    protected function algorithmOptions(): array
    {
        $methods = $this->effectiveAlgorithms()?->toMethodsArray() ?? [];
        $options = [];

        if (isset($methods['kex']) && is_string($methods['kex'])) {
            $options[] = 'KexAlgorithms=' . $methods['kex'];
        }

        if (isset($methods['hostkey']) && is_string($methods['hostkey'])) {
            $options[] = 'HostKeyAlgorithms=' . $methods['hostkey'];
        }

        $ciphers = $this->bidirectionalAlgorithm($methods, 'crypt', 'ciphers');
        if ($ciphers !== null) {
            $options[] = 'Ciphers=' . $ciphers;
        }

        $macs = $this->bidirectionalAlgorithm($methods, 'mac', 'MACs');
        if ($macs !== null) {
            $options[] = 'MACs=' . $macs;
        }

        $compression = $this->bidirectionalAlgorithm($methods, 'comp', 'compression');
        if ($compression !== null) {
            $options[] = 'Compression=' . ($compression === 'none' ? 'no' : 'yes');
        }

        return $options;
    }

    /**
     * Get the effective algorithm policy.
     */
    protected function effectiveAlgorithms(): ?SshAlgorithms
    {
        return $this->connection->getAlgorithms()
            ?? SshAlgorithms::fromArray($this->config->array('ssh.algorithms'));
    }

    /**
     * Get a bidirectional OpenSSH algorithm list from ext-ssh2 methods.
     *
     * @param array<string, mixed> $methods
     */
    protected function bidirectionalAlgorithm(array $methods, string $key, string $label): ?string
    {
        $clientToServer = $methods['client_to_server'][$key] ?? null;
        $serverToClient = $methods['server_to_client'][$key] ?? null;

        if ($clientToServer !== null && ! is_string($clientToServer)) {
            throw new SshException("The SSH {$label} algorithm policy is invalid.");
        }

        if ($serverToClient !== null && ! is_string($serverToClient)) {
            throw new SshException("The SSH {$label} algorithm policy is invalid.");
        }

        if ($clientToServer !== $serverToClient) {
            throw new SshException("rsync cannot honor directional SSH {$label} algorithm policies because OpenSSH applies one list in both directions.");
        }

        return $clientToServer;
    }

    /**
     * Build the remote rsync destination.
     */
    protected function remoteDestination(): string
    {
        $username = $this->connection->username();
        $host = $this->connection->host();

        if (str_contains($host, ':') && ! (str_starts_with($host, '[') && str_ends_with($host, ']'))) {
            $host = "[{$host}]";
        }

        $prefix = $username !== null && $username !== '' ? "{$username}@{$host}" : $host;

        $path = str_starts_with($this->destination, ':') ? './' . $this->destination : $this->destination;

        return "{$prefix}:{$path}";
    }

    /**
     * Write a temporary private key file when the connection uses in-memory key auth.
     */
    protected function writeTemporaryKey(): ?string
    {
        $credential = $this->connection->credential();

        if (! $credential instanceof PrivateKeyCredential) {
            return null;
        }

        $directory = $this->config->nullableString('ssh.rsync.temp_key_dir', null) ?? sys_get_temp_dir();

        if ($directory === '' || ! is_dir($directory) || ! is_writable($directory)) {
            throw new SshException("The rsync temporary key directory [{$directory}] must be a writable directory.");
        }

        $resolvedDirectory = realpath($directory);
        if ($resolvedDirectory === false) {
            throw new SshException("Unable to resolve the rsync temporary key directory [{$directory}].");
        }

        // Hypervel converts filesystem warnings before false can be returned; preserve the OS reason as the previous exception.
        try {
            $path = tempnam($directory, 'hypervel-ssh-rsync-');
        } catch (ErrorException $exception) {
            throw new SshException('Unable to create a temporary SSH key file for rsync.', previous: $exception);
        }

        if ($path === false) {
            throw new SshException('Unable to create a temporary SSH key file for rsync.');
        }

        try {
            if (realpath(dirname($path)) !== $resolvedDirectory) {
                throw new SshException('The temporary SSH key file was created outside the configured rsync directory.');
            }

            try {
                $permissionsChanged = chmod($path, 0600);
            } catch (ErrorException $exception) {
                throw new SshException('Unable to secure the temporary SSH key file for rsync.', previous: $exception);
            }

            if (! $permissionsChanged) {
                throw new SshException('Unable to secure the temporary SSH key file for rsync.');
            }

            try {
                $stream = fopen($path, 'wb');
            } catch (ErrorException $exception) {
                throw new SshException('Unable to open the temporary SSH key file for rsync.', previous: $exception);
            }

            if (! is_resource($stream)) {
                throw new SshException('Unable to open the temporary SSH key file for rsync.');
            }

            $contents = $credential->privateKey()->toOpenSsh();
            $length = strlen($contents);
            $offset = 0;
            $firstException = null;

            try {
                while ($offset < $length) {
                    $written = fwrite($stream, substr($contents, $offset));

                    if ($written === false || $written === 0) {
                        throw new SshException('Unable to write the complete temporary SSH key file for rsync.');
                    }

                    $offset += $written;
                }
            } catch (Throwable $exception) {
                $firstException = $exception;
            }

            try {
                fclose($stream);
            } catch (Throwable $exception) {
                $firstException = Coroutine::preferCancellation($firstException, $exception);
            }

            if ($firstException !== null) {
                throw $firstException;
            }
        } catch (Throwable $exception) {
            try {
                $this->removeTemporaryKey($path);
            } catch (Throwable $cleanupException) {
                $exception = Coroutine::preferCancellation($exception, $cleanupException);
            }

            throw $exception;
        }

        return $path;
    }

    /**
     * Remove an owned temporary private-key file.
     */
    protected function removeTemporaryKey(string $path): void
    {
        if (! is_file($path)) {
            return;
        }

        try {
            $removed = unlink($path);
        } catch (ErrorException $exception) {
            throw new SshException('Unable to remove the temporary SSH key file for rsync.', previous: $exception);
        }

        if (! $removed) {
            throw new SshException('Unable to remove the temporary SSH key file for rsync.');
        }
    }

    /**
     * Dispatch a guarded rsync failure event.
     */
    protected function dispatchRsyncFailed(Throwable $exception, float $startedAt): void
    {
        $this->dispatchIfListening(RsyncFailed::class, fn () => new RsyncFailed(
            operationId: $this->connection->getOperationId(),
            target: $this->connection->targetIdentity(),
            source: $this->source,
            destination: $this->destination,
            exception: $exception,
            durationMs: $this->durationMs($startedAt),
            correlationId: $this->connection->getCorrelationId(),
        ));
    }

    /**
     * Get a monotonic timestamp in seconds.
     */
    protected function monotonicSeconds(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * Get elapsed operation time in milliseconds.
     */
    protected function durationMs(float $startedAt): float
    {
        return ($this->monotonicSeconds() - $startedAt) * 1000;
    }
}
