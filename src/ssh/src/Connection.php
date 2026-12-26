<?php

declare(strict_types=1);

namespace Hypervel\Ssh;

use Closure;
use ErrorException;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Ssh\Command\CommandString;
use Hypervel\Ssh\Command\StreamType;
use Hypervel\Ssh\Command\SudoInput;
use Hypervel\Ssh\Events\CommandExecuted;
use Hypervel\Ssh\Events\CommandFailed;
use Hypervel\Ssh\Events\ConnectionReleased;
use Hypervel\Ssh\Events\DirectorySynced;
use Hypervel\Ssh\Events\FileDownloaded;
use Hypervel\Ssh\Events\FileTransferFailed;
use Hypervel\Ssh\Events\FileUploaded;
use Hypervel\Ssh\Events\ScriptExecuted;
use Hypervel\Ssh\Events\ScriptFailed;
use Hypervel\Ssh\Events\SessionConnected;
use Hypervel\Ssh\Events\SessionDisconnected;
use Hypervel\Ssh\Events\TerminalClosed;
use Hypervel\Ssh\Events\TerminalOpened;
use Hypervel\Ssh\Events\TunnelClosed;
use Hypervel\Ssh\Events\TunnelOpened;
use Hypervel\Ssh\Exceptions\CommandException;
use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\Exceptions\SudoAuthenticationException;
use Hypervel\Ssh\Exceptions\TimeoutException;
use Hypervel\Ssh\HostKey\HostKeyPolicy;
use Hypervel\Ssh\Sftp\Sftp;
use Hypervel\Ssh\Support\Deadline;
use Hypervel\Ssh\Support\DispatchesSshEvents;
use Hypervel\Ssh\Support\TargetIdentity;
use Hypervel\Ssh\Terminal\Terminal;
use Hypervel\Ssh\Transfer\DirectorySync;
use Hypervel\Ssh\Transfer\DirectorySyncResult;
use Hypervel\Ssh\Transfer\DirectoryUploader;
use Hypervel\Ssh\Transfer\DirectoryUploadResult;
use Hypervel\Ssh\Transfer\Downloader;
use Hypervel\Ssh\Transfer\Uploader;
use Hypervel\Ssh\Tunnel\Tunnel;
use Hypervel\Support\Sleep;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

use function array_reverse;
use function bin2hex;
use function ceil;
use function count;
use function explode;
use function feof;
use function fread;
use function function_exists;
use function fwrite;
use function hrtime;
use function implode;
use function is_int;
use function is_resource;
use function is_string;
use function min;
use function random_bytes;
use function rtrim;
use function sprintf;
use function str_ends_with;
use function stream_get_meta_data;
use function stream_set_blocking;
use function stream_set_timeout;
use function strlen;
use function substr;

class Connection
{
    use DispatchesSshEvents;

    protected const READ_CHUNK_BYTES = 8192;

    protected const float STREAM_YIELD_INTERVAL = 0.05;

    protected const MIN_READ_BACKOFF_US = 200;

    protected const MAX_READ_BACKOFF_US = 20000;

    /**
     * @var array<int, Closure>
     */
    protected array $disconnectCallbacks = [];

    protected int $liveChannels = 0;

    protected string $remoteTemporaryDirectory;

    public function __construct(
        protected mixed $session = null,
        protected ?Deadline $deadline = null,
        protected ?TargetIdentity $target = null,
        protected bool $captureOutputInEvents = false,
        protected int $transferBufferSize = 262144,
        string $remoteTemporaryDirectory = '/tmp',
        ?Dispatcher $events = null,
    ) {
        if ($this->transferBufferSize <= 0) {
            throw new InvalidArgumentException('The SSH transfer buffer size must be positive.');
        }

        if ($remoteTemporaryDirectory === '') {
            throw new InvalidArgumentException('The SSH remote temporary directory must not be empty.');
        }

        $this->remoteTemporaryDirectory = rtrim($remoteTemporaryDirectory, '/') ?: '/';
        $this->deadline ??= new Deadline;
        $this->setEventDispatcher($events);
    }

    /**
     * Keep ownership of the live resources on this instance.
     */
    private function __clone(): void
    {
    }

    /**
     * Disconnect the SSH session.
     */
    public function disconnect(): void
    {
        $session = $this->session;
        $this->session = null;
        $callbacks = array_reverse($this->disconnectCallbacks);
        $this->disconnectCallbacks = [];
        $firstException = null;

        if ($session !== null) {
            try {
                $this->callSsh2('ssh2_disconnect', $session);
            } catch (Throwable $exception) {
                $firstException = $exception;
            }
        }

        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $exception) {
                $firstException = Coroutine::preferCancellation($firstException, $exception);
            }
        }

        if ($firstException !== null) {
            throw $firstException;
        }
    }

    /**
     * Register a disconnect cleanup callback.
     */
    public function disconnecting(Closure $callback): static
    {
        $this->disconnectCallbacks[] = $callback;

        return $this;
    }

    /**
     * Get the remote temporary directory.
     */
    public function remoteTemporaryDirectory(): string
    {
        return $this->remoteTemporaryDirectory;
    }

    /**
     * Dispatch the logical session-connected event.
     */
    public function dispatchSessionConnected(OperationContext $context, HostKeyPolicy $hostKeyPolicy, bool $reused): void
    {
        $this->dispatchIfListening(SessionConnected::class, fn () => new SessionConnected(
            operationId: $context->operationId,
            target: $this->targetIdentity(),
            hostKeyPolicy: $hostKeyPolicy,
            reused: $reused,
            correlationId: $context->correlationId,
        ));
    }

    /**
     * Dispatch the logical session-disconnected event.
     */
    public function dispatchSessionDisconnected(OperationContext $context): void
    {
        $this->dispatchIfListening(SessionDisconnected::class, fn () => new SessionDisconnected(
            operationId: $context->operationId,
            target: $this->targetIdentity(),
            correlationId: $context->correlationId,
        ));
    }

    /**
     * Dispatch the logical connection-release event.
     */
    public function dispatchConnectionReleased(OperationContext $context, bool $pooled): void
    {
        $this->dispatchIfListening(ConnectionReleased::class, fn () => new ConnectionReleased(
            operationId: $context->operationId,
            target: $this->targetIdentity(),
            pooled: $pooled,
            correlationId: $context->correlationId,
        ));
    }

    /**
     * Run a command on the SSH session.
     */
    public function run(
        OperationContext $context,
        string $command,
        ?callable $output = null,
        #[SensitiveParameter]
        SudoInput|string|null $input = null,
        bool $pty = false,
        bool $capture = true,
    ): CommandResult {
        if ($this->session === null) {
            throw new SshException('The SSH connection is not connected.');
        }

        $startedAt = $this->monotonicSeconds();

        try {
            $result = $this->deadline()->run(
                fn () => $this->runCommand($context, $command, $output, $input, $pty, $capture),
                $context->commandTimeout,
                'command',
            );
        } catch (Throwable $exception) {
            try {
                throw $exception;
            } finally {
                $this->dispatchCommandFailed($context, $command, $exception, $startedAt);
            }
        }

        if ($result->failed()) {
            $this->dispatchCommandFailed(
                $context,
                $command,
                new CommandException("The SSH command [{$command}] failed with exit code [{$result->exitCode()}].", $result),
                $startedAt,
            );

            return $result;
        }

        $this->dispatchIfListening(CommandExecuted::class, fn () => new CommandExecuted(
            operationId: $context->operationId,
            target: $this->targetIdentity(),
            command: $command,
            exitCode: $result->exitCode(),
            durationMs: $this->durationMs($startedAt),
            stdout: $this->captureOutputInEvents && $capture ? $result->output() : null,
            stderr: $this->captureOutputInEvents && $capture ? $result->errorOutput() : null,
            correlationId: $context->correlationId,
        ));

        return $result;
    }

    /**
     * Determine if the SSH session can still open and complete a command channel.
     */
    public function isAlive(OperationContext $context, float $timeout): bool
    {
        if ($this->session === null) {
            return false;
        }

        try {
            $this->deadline()->run(
                fn () => $this->runCommand($context, 'true', null, null, false, capture: false),
                $timeout,
                'connection health check',
            );

            return true;
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return false;
        }
    }

    /**
     * Open an SFTP handle for this SSH connection.
     */
    public function sftp(Closure $callback): mixed
    {
        $sftp = $this->openSftp();

        try {
            return $callback($sftp);
        } finally {
            $sftp->close();
        }
    }

    /**
     * Upload a local file to a remote path.
     */
    public function upload(
        OperationContext $context,
        string $localPath,
        string $remotePath,
        bool $sudo = false,
        ?int $mode = null,
        ?string $owner = null,
        #[SensitiveParameter]
        ?string $sudoPassword = null,
        ?string $sudoUser = null,
    ): int {
        $startedAt = $this->monotonicSeconds();

        try {
            $bytes = $this->sftp(fn (Sftp $sftp): int => $sudo
                ? $this->uploadWithSudo($context, $sftp, $localPath, $remotePath, $mode, $owner, $sudoPassword, $sudoUser)
                : $this->uploader($sftp, $context)->upload($localPath, $remotePath, mode: $mode));
        } catch (Throwable $exception) {
            try {
                throw $exception;
            } finally {
                $this->dispatchTransferFailed($context, $localPath, $remotePath, $exception, $startedAt);
            }
        }

        $this->dispatchIfListening(FileUploaded::class, fn () => new FileUploaded(
            operationId: $context->operationId,
            target: $this->targetIdentity(),
            localPath: $localPath,
            remotePath: $remotePath,
            bytes: $bytes,
            durationMs: $this->durationMs($startedAt),
            correlationId: $context->correlationId,
        ));

        return $bytes;
    }

    /**
     * Create an uploader that can replace a file through the same SSH session.
     */
    protected function uploader(Sftp $sftp, OperationContext $context): Uploader
    {
        return new Uploader($sftp, $this->transferBufferSize, function (string $from, string $to) use ($sftp, $context): int {
            $source = $sftp->absolutePath($from);
            $quotedSource = CommandString::escapeArgument($source);
            $command = 'mv -f -T -- ' . $quotedSource . ' ' . CommandString::escapeArgument($sftp->absolutePath($to))
                . ' && printf %s ' . $quotedSource;

            // A forced command can ignore mv and still exit successfully.
            $confirmation = '';
            $length = strlen($source);
            $result = $this->run($context, $command, static function (StreamType $stream, string $chunk) use (&$confirmation, $length): void {
                if ($stream === StreamType::Stdout) {
                    $confirmation = substr($confirmation . $chunk, -$length);
                }
            }, capture: false);

            if ($result->successful() && $confirmation !== $source) {
                throw new SftpException("The server did not confirm replacement of remote file [{$to}].");
            }

            return $result->exitCode();
        });
    }

    /**
     * Upload a local file through a temporary path and sudo install it into place.
     */
    protected function uploadWithSudo(
        OperationContext $context,
        Sftp $sftp,
        string $localPath,
        string $remotePath,
        ?int $mode,
        ?string $owner,
        #[SensitiveParameter]
        ?string $sudoPassword,
        ?string $sudoUser,
    ): int {
        $temporaryPath = $this->remoteTemporaryPath('hypervel-ssh-upload-' . bin2hex(random_bytes(8)));
        $operationException = null;

        try {
            $bytes = $this->uploader($sftp, $context)->upload(
                $localPath,
                $temporaryPath,
                mode: 0600,
            );
            $command = $this->installCommand($localPath, $temporaryPath, $remotePath, $mode, $owner);
            $input = CommandString::sudoInput($sudoPassword, null, $command, $sudoUser);
            $result = $this->run(
                $context,
                CommandString::withSudo($command, $sudoPassword, $sudoUser),
                input: $input,
            );
            if ($input instanceof SudoInput) {
                $input->ensureAuthenticated($result);
            }
            $result->throw();

            return $bytes;
        } catch (Throwable $exception) {
            $operationException = $exception;

            throw $exception;
        } finally {
            try {
                if ($sftp->exists($temporaryPath)) {
                    $sftp->delete($temporaryPath);
                }
            } catch (Throwable $cleanupException) {
                throw Coroutine::preferCancellation($operationException, $cleanupException);
            }
        }
    }

    /**
     * Resolve a path under the configured remote temporary directory.
     */
    protected function remoteTemporaryPath(string $filename): string
    {
        return $this->remoteTemporaryDirectory === '/'
            ? '/' . $filename
            : $this->remoteTemporaryDirectory . '/' . $filename;
    }

    /**
     * Build the sudo install command for a privileged upload.
     */
    protected function installCommand(
        string $localPath,
        string $temporaryPath,
        string $remotePath,
        ?int $mode,
        ?string $owner,
    ): string {
        $mode = $this->resolveUploadMode($localPath, $mode);

        $parts = ['install', '-m', CommandString::escapeArgument(sprintf('%04o', $mode))];

        if ($owner !== null) {
            $ownerParts = explode(':', $owner, 2);
            $ownerUser = $ownerParts[0];
            $ownerGroup = $ownerParts[1] ?? null;

            if ($ownerUser === '') {
                throw new InvalidArgumentException('The SSH upload owner must include a user name.');
            }

            $parts[] = '-o';
            $parts[] = CommandString::escapeArgument($ownerUser);

            if ($ownerGroup !== null && $ownerGroup !== '') {
                $parts[] = '-g';
                $parts[] = CommandString::escapeArgument($ownerGroup);
            }
        }

        $parts[] = '--';
        $parts[] = CommandString::escapeArgument($temporaryPath);
        $parts[] = CommandString::escapeArgument($remotePath);

        return implode(' ', $parts);
    }

    /**
     * Resolve the final mode for an uploaded file.
     */
    protected function resolveUploadMode(string $localPath, ?int $mode): int
    {
        if ($mode === null) {
            // Hypervel converts filesystem warnings before false can be returned; preserve the OS reason as the previous exception.
            try {
                $permissions = fileperms($localPath);
            } catch (ErrorException $exception) {
                throw new SftpException("Unable to read local file permissions for [{$localPath}].", previous: $exception);
            }

            if ($permissions === false) {
                throw new SftpException("Unable to read local file permissions for [{$localPath}].");
            }

            $mode = $permissions & 0777;
        }

        if ($mode < 0 || $mode > 07777) {
            throw new InvalidArgumentException('The SSH upload mode must be between 0000 and 07777.');
        }

        return $mode;
    }

    /**
     * Download a remote file to a local path.
     */
    public function download(OperationContext $context, string $remotePath, string $localPath): int
    {
        $startedAt = $this->monotonicSeconds();

        try {
            $bytes = $this->sftp(
                fn (Sftp $sftp): int => (new Downloader($sftp, $this->transferBufferSize))->download($remotePath, $localPath),
            );
        } catch (Throwable $exception) {
            try {
                throw $exception;
            } finally {
                $this->dispatchTransferFailed($context, $remotePath, $localPath, $exception, $startedAt);
            }
        }

        $this->dispatchIfListening(FileDownloaded::class, fn () => new FileDownloaded(
            operationId: $context->operationId,
            target: $this->targetIdentity(),
            remotePath: $remotePath,
            localPath: $localPath,
            bytes: $bytes,
            durationMs: $this->durationMs($startedAt),
            correlationId: $context->correlationId,
        ));

        return $bytes;
    }

    /**
     * Upload a local directory to a remote directory.
     */
    public function uploadDirectory(OperationContext $context, string $localDirectory, string $remoteDirectory): DirectoryUploadResult
    {
        $startedAt = $this->monotonicSeconds();

        try {
            $result = $this->sftp(
                fn (Sftp $sftp): DirectoryUploadResult => (new DirectoryUploader($sftp, $this->transferBufferSize, $this->uploader($sftp, $context)))
                    ->upload($localDirectory, $remoteDirectory),
            );
        } catch (Throwable $exception) {
            try {
                throw $exception;
            } finally {
                $this->dispatchTransferFailed($context, $localDirectory, $remoteDirectory, $exception, $startedAt);
            }
        }

        $this->dispatchIfListening(DirectorySynced::class, fn () => new DirectorySynced(
            operationId: $context->operationId,
            target: $this->targetIdentity(),
            localDirectory: $localDirectory,
            remoteDirectory: $remoteDirectory,
            uploaded: $result->count(),
            skipped: 0,
            deleted: 0,
            durationMs: $this->durationMs($startedAt),
            correlationId: $context->correlationId,
        ));

        return $result;
    }

    /**
     * Synchronize a local directory to a remote directory.
     */
    public function sync(OperationContext $context, string $localDirectory, string $remoteDirectory, bool $delete = false, bool $checksum = false): DirectorySyncResult
    {
        $startedAt = $this->monotonicSeconds();

        try {
            $result = $this->sftp(
                fn (Sftp $sftp): DirectorySyncResult => (new DirectorySync($sftp, $this->transferBufferSize, $this->uploader($sftp, $context)))
                    ->sync($localDirectory, $remoteDirectory, $delete, $checksum),
            );
        } catch (Throwable $exception) {
            try {
                throw $exception;
            } finally {
                $this->dispatchTransferFailed($context, $localDirectory, $remoteDirectory, $exception, $startedAt);
            }
        }

        $this->dispatchIfListening(DirectorySynced::class, fn () => new DirectorySynced(
            operationId: $context->operationId,
            target: $this->targetIdentity(),
            localDirectory: $localDirectory,
            remoteDirectory: $remoteDirectory,
            uploaded: count($result->uploaded()),
            skipped: count($result->skipped()),
            deleted: count($result->deleted()),
            durationMs: $this->durationMs($startedAt),
            correlationId: $context->correlationId,
        ));

        return $result;
    }

    /**
     * Dispatch a guarded script success event.
     */
    public function dispatchScriptExecuted(OperationContext $context, CommandResult $result, float $startedAt): void
    {
        $this->dispatchIfListening(ScriptExecuted::class, fn () => new ScriptExecuted(
            operationId: $context->operationId,
            target: $this->targetIdentity(),
            exitCode: $result->exitCode(),
            durationMs: $this->durationMs($startedAt),
            correlationId: $context->correlationId,
        ));
    }

    /**
     * Dispatch a guarded script failure event.
     */
    public function dispatchScriptFailed(OperationContext $context, #[SensitiveParameter] Throwable $exception, float $startedAt): void
    {
        $this->dispatchIfListening(ScriptFailed::class, fn () => new ScriptFailed(
            operationId: $context->operationId,
            target: $this->targetIdentity(),
            exception: $this->exceptionForEvent($exception, 'script'),
            durationMs: $this->durationMs($startedAt),
            correlationId: $context->correlationId,
        ));
    }

    /**
     * Open an interactive terminal.
     *
     * @param null|array<string, string> $environment
     */
    public function terminal(
        OperationContext $context,
        string $term = 'xterm-256color',
        int $width = 80,
        int $height = 25,
        ?array $environment = null,
    ): Terminal {
        if ($this->session === null) {
            throw new SshException('The SSH connection is not connected.');
        }

        ConnectionResolver::releaseIdleConnections();

        // ext-ssh2 warns before returning false; Swoole confines suppression to this coroutine.
        $stream = @$this->callSsh2('ssh2_shell', $this->session, $term, $environment, $width, $height);

        if (! is_resource($stream)) {
            throw new SshException('Unable to open an SSH terminal.');
        }

        $this->configureChannelStream($stream, $context->readTimeout);

        ++$this->liveChannels;

        try {
            $this->dispatchIfListening(TerminalOpened::class, fn () => new TerminalOpened(
                operationId: $context->operationId,
                target: $this->targetIdentity(),
                term: $term,
                width: $width,
                height: $height,
                correlationId: $context->correlationId,
            ));
        } catch (Throwable $exception) {
            --$this->liveChannels;

            try {
                fclose($stream);
            } catch (Throwable $cleanupException) {
                $exception = Coroutine::preferCancellation($exception, $cleanupException);
            }

            throw $exception;
        }

        return new Terminal($stream, function () use ($context): void {
            --$this->liveChannels;
            $this->dispatchIfListening(TerminalClosed::class, fn () => new TerminalClosed(
                operationId: $context->operationId,
                target: $this->targetIdentity(),
                correlationId: $context->correlationId,
            ));
        });
    }

    /**
     * Determine if this connection has attached terminal or tunnel channels.
     */
    public function hasLiveChannels(): bool
    {
        return $this->liveChannels > 0;
    }

    /**
     * Open a direct SSH tunnel stream.
     */
    public function tunnel(OperationContext $context, string $host, int $port): Tunnel
    {
        if ($this->session === null) {
            throw new SshException('The SSH connection is not connected.');
        }

        ConnectionResolver::releaseIdleConnections();

        // ext-ssh2 warns before returning false; Swoole confines suppression to this coroutine.
        $stream = @$this->callSsh2('ssh2_tunnel', $this->session, $host, $port);

        if (! is_resource($stream)) {
            throw new SshException("Unable to open SSH tunnel to [{$host}:{$port}].");
        }

        $this->configureChannelStream($stream, $context->readTimeout);

        ++$this->liveChannels;

        try {
            $this->dispatchIfListening(TunnelOpened::class, fn () => new TunnelOpened(
                operationId: $context->operationId,
                target: $this->targetIdentity(),
                remoteHost: $host,
                remotePort: $port,
                correlationId: $context->correlationId,
            ));
        } catch (Throwable $exception) {
            --$this->liveChannels;

            try {
                fclose($stream);
            } catch (Throwable $cleanupException) {
                $exception = Coroutine::preferCancellation($exception, $cleanupException);
            }

            throw $exception;
        }

        return new Tunnel($stream, $host, $port, function () use ($context, $host, $port): void {
            --$this->liveChannels;
            $this->dispatchIfListening(TunnelClosed::class, fn () => new TunnelClosed(
                operationId: $context->operationId,
                target: $this->targetIdentity(),
                remoteHost: $host,
                remotePort: $port,
                correlationId: $context->correlationId,
            ));
        });
    }

    /**
     * Prevent live SSH connections from being serialized.
     */
    public function __serialize(): array
    {
        throw new SshException('Live SSH connections cannot be serialized. Recreate the connection inside the job or request that uses it.');
    }

    /**
     * Run a command without applying the aggregate command deadline.
     */
    protected function runCommand(
        OperationContext $context,
        string $command,
        ?callable $output,
        #[SensitiveParameter]
        SudoInput|string|null $input,
        bool $pty,
        bool $capture = true,
    ): CommandResult {
        // ext-ssh2 warns before returning false; Swoole confines suppression to this coroutine.
        $invocation = $input instanceof SudoInput ? $input->nativeCommand($pty) : $command;
        $stream = @$this->callSsh2('ssh2_exec', $this->session, $invocation, $pty ? 'xterm-256color' : null);
        if (! is_resource($stream)) {
            throw new CommandException("The SSH command [{$command}] could not be executed.");
        }

        try {
            // ext-ssh2 warns before returning false; Swoole confines suppression to this coroutine.
            $errorStream = @$this->callSsh2('ssh2_fetch_stream', $stream, SSH2_STREAM_STDERR);
            if (! is_resource($errorStream)) {
                throw new CommandException("The SSH command [{$command}] stderr stream could not be opened.");
            }

            try {
                $this->configureChannelStream($stream, $context->readTimeout);
                $this->configureChannelStream($errorStream, $context->readTimeout);
                [$stdout, $stderr] = $this->readCommandStreams($stream, $errorStream, $output, $context->readTimeout, $capture, $input ?? '', $pty);

                /** @var array<string, mixed> $metadata */
                $metadata = stream_get_meta_data($stream);
                $exitCode = isset($metadata['exit_status']) && is_int($metadata['exit_status'])
                    ? $metadata['exit_status']
                    : 0;

                if (is_string($metadata['exit_signal'] ?? null) && $metadata['exit_signal'] !== '' && $exitCode === 0) {
                    $exitCode = 1;
                }

                return new CommandResult($exitCode, $stdout, $stderr, $command);
            } finally {
                fclose($errorStream);
            }
        } catch (Throwable $exception) {
            if (function_exists('ssh2_send_signal')) {
                // The server can refuse TERM. Preserve the original command failure.
                @$this->callSsh2('ssh2_send_signal', $stream, 'TERM');
            }

            throw $exception;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Configure a Swoole SSH2 channel stream.
     *
     * In Swoole's SSH2 wrapper, stream blocking only toggles a channel flag that
     * lets stream_set_timeout() bound coroutine socket polls; libssh2 remains
     * non-blocking and the worker still yields while waiting.
     *
     * @param resource $stream
     */
    protected function configureChannelStream(mixed $stream, int $readTimeout): void
    {
        if (! is_resource($stream)) {
            return;
        }

        stream_set_blocking($stream, true);

        if ($readTimeout > 0) {
            stream_set_timeout($stream, $readTimeout);
        }
    }

    /**
     * Read command streams together so neither stdout nor stderr can fill its channel window.
     *
     * @param resource $stdoutStream
     * @param resource $stderrStream
     * @return array{0: string, 1: string}
     */
    protected function readCommandStreams(
        mixed $stdoutStream,
        mixed $stderrStream,
        ?callable $output,
        int $readTimeout,
        bool $capture = true,
        #[SensitiveParameter]
        SudoInput|string $input = '',
        bool $pty = false,
    ): array {
        stream_set_blocking($stdoutStream, false);
        stream_set_blocking($stderrStream, false);

        $stdout = '';
        $stderr = '';
        $stdoutOpen = true;
        $stderrOpen = true;
        $outputHandled = false;
        $backoffUs = self::MIN_READ_BACKOFF_US;
        $now = $this->monotonicSeconds();
        $nextYield = $now + self::STREAM_YIELD_INTERVAL;
        $deadline = $readTimeout > 0 ? $now + $readTimeout : null;

        $data = is_string($input) ? $input : '';
        $offset = 0;
        $eofSent = false;
        $terminalEofPending = $pty;

        while (true) {
            $progressed = false;

            $written = 0;
            if (! $eofSent) {
                if ($offset === strlen($data) && $input instanceof SudoInput) {
                    $data = $input->take();
                    $offset = 0;
                }

                if ($offset < strlen($data)) {
                    $written = fwrite($stdoutStream, substr($data, $offset, self::READ_CHUNK_BYTES));
                    if ($written === false) {
                        throw new CommandException('Unable to write stdin to the SSH command channel.');
                    }
                    $offset += $written;
                }

                if ($offset === strlen($data) && (! $input instanceof SudoInput || $input->finished())) {
                    if ($terminalEofPending) {
                        // A canonical terminal needs one EOF to release a partial line and another to end input.
                        $data = $data === '' || str_ends_with($data, "\n") ? "\x04" : "\x04\x04";
                        $offset = 0;
                        $terminalEofPending = false;
                    } else {
                        if (@$this->callSsh2('ssh2_send_eof', $stdoutStream) !== true) {
                            throw new CommandException('Unable to signal EOF to the SSH command channel.');
                        }
                        $eofSent = true;
                    }
                }
            }

            if ($stdoutOpen) {
                [$chunk, $stdoutOpen] = $this->readCommandStream($stdoutStream, $stdoutOpen);
                $progressed = $chunk !== '';
                if ($input instanceof SudoInput && $pty) {
                    $chunk = $input->filter($chunk, ! $stdoutOpen);
                }

                if ($chunk !== '') {
                    if ($capture) {
                        $stdout .= $chunk;
                    }

                    if ($output !== null) {
                        $output(StreamType::Stdout, $chunk);
                        $outputHandled = true;
                    }
                }
            }

            if ($stderrOpen) {
                [$chunk, $stderrOpen] = $this->readCommandStream($stderrStream, $stderrOpen);
                $progressed = $progressed || $chunk !== '';
                if ($input instanceof SudoInput && ! $pty) {
                    $chunk = $input->filter($chunk, ! $stderrOpen);
                }

                if ($chunk !== '') {
                    if ($capture) {
                        $stderr .= $chunk;
                    }

                    if ($output !== null) {
                        $output(StreamType::Stderr, $chunk);
                        $outputHandled = true;
                    }
                }
            }

            $now = $this->monotonicSeconds();
            if ($progressed) {
                $backoffUs = self::MIN_READ_BACKOFF_US;
                $deadline = $readTimeout > 0 ? $now + $readTimeout : null;
            }

            $busy = $progressed || $written > 0;
            $finished = ! $stdoutOpen && ! $stderrOpen;
            if (! $finished && $busy && $now < $nextYield && ($deadline === null || $now < $deadline)) {
                continue;
            }

            if ($outputHandled) {
                // Output callbacks may query; return their sessions once before waiting for more output.
                ConnectionResolver::releaseIdleConnections();
                $outputHandled = false;
            }

            if ($finished) {
                break;
            }

            // Releasing can suspend, so the idle allowance is measured afterwards and bounds the sleep.
            $remaining = $deadline === null ? null : $deadline - $this->monotonicSeconds();

            if ($remaining !== null && $remaining <= 0) {
                throw new TimeoutException("The SSH command produced no output for {$readTimeout} seconds.");
            }

            if ($busy) {
                // An always-ready stream still needs to give the command deadline and other requests a turn.
                Sleep::usleep(1);
            } else {
                Sleep::usleep($remaining === null ? $backoffUs : min($backoffUs, (int) ceil($remaining * 1e6)));
                $backoffUs = min($backoffUs * 2, self::MAX_READ_BACKOFF_US);
            }

            $nextYield = $this->monotonicSeconds() + self::STREAM_YIELD_INTERVAL;
        }

        return [$stdout, $stderr];
    }

    /**
     * Read a chunk from one nonblocking command stream.
     *
     * @param resource $stream
     * @return array{0: string, 1: bool}
     */
    protected function readCommandStream(mixed $stream, bool $open): array
    {
        if (! $open) {
            return ['', false];
        }

        $chunk = fread($stream, self::READ_CHUNK_BYTES);

        if ($chunk === false) {
            throw new CommandException('Unable to read from the SSH command channel.');
        }

        if ($chunk === '') {
            // A nonblocking SSH2 channel returns an empty read when no data is ready; EOF is the close signal.
            return ['', ! feof($stream)];
        }

        return [$chunk, true];
    }

    /**
     * Call a Swoole-provided ssh2_* function dynamically.
     *
     * @param callable-string $function
     */
    protected function callSsh2(string $function, mixed ...$parameters): mixed
    {
        return $function(...$parameters);
    }

    /**
     * Open an SFTP subsystem.
     */
    private function openSftp(): Sftp
    {
        if ($this->session === null) {
            throw new SshException('The SSH connection is not connected.');
        }

        ConnectionResolver::releaseIdleConnections();

        // ext-ssh2 warns before returning false; Swoole confines suppression to this coroutine.
        $sftp = @$this->callSsh2('ssh2_sftp', $this->session);

        if (! is_resource($sftp)) {
            throw new SshException('Unable to initialize the SSH SFTP subsystem.');
        }

        return new Sftp($sftp);
    }

    /**
     * Get the deadline helper.
     */
    protected function deadline(): Deadline
    {
        return $this->deadline ??= new Deadline;
    }

    /**
     * Dispatch a command failure event.
     */
    protected function dispatchCommandFailed(
        OperationContext $context,
        string $command,
        #[SensitiveParameter]
        Throwable $exception,
        float $startedAt,
    ): void {
        $this->dispatchIfListening(CommandFailed::class, fn () => new CommandFailed(
            operationId: $context->operationId,
            target: $this->targetIdentity(),
            command: $command,
            exception: $this->exceptionForEvent($exception),
            durationMs: $this->durationMs($startedAt),
            correlationId: $context->correlationId,
        ));
    }

    /**
     * Keep command output private unless the application opted into capturing it.
     */
    protected function exceptionForEvent(#[SensitiveParameter] Throwable $exception, ?string $operation = null): Throwable
    {
        if ($this->captureOutputInEvents || ! $exception instanceof CommandException || ($result = $exception->result()) === null) {
            return $exception;
        }

        $command = $result->command();
        $operation ??= $command === null ? 'command' : "command [{$command}]";
        $summary = new CommandResult($result->exitCode(), command: $command);

        return $exception instanceof SudoAuthenticationException
            ? new SudoAuthenticationException($summary)
            : new CommandException("The SSH {$operation} failed with exit code [{$summary->exitCode()}].", $summary);
    }

    /**
     * Dispatch a transfer failure event.
     */
    protected function dispatchTransferFailed(
        OperationContext $context,
        string $sourcePath,
        string $destinationPath,
        #[SensitiveParameter]
        Throwable $exception,
        float $startedAt,
    ): void {
        $this->dispatchIfListening(FileTransferFailed::class, fn () => new FileTransferFailed(
            operationId: $context->operationId,
            target: $this->targetIdentity(),
            sourcePath: $sourcePath,
            destinationPath: $destinationPath,
            exception: $this->exceptionForEvent($exception),
            durationMs: $this->durationMs($startedAt),
            correlationId: $context->correlationId,
        ));
    }

    /**
     * Get the target identity.
     */
    protected function targetIdentity(): TargetIdentity
    {
        return $this->target ??= new TargetIdentity('', 0);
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
