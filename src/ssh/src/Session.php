<?php

declare(strict_types=1);

namespace Hypervel\Ssh;

use Closure;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Ssh\Command\CommandBuilder;
use Hypervel\Ssh\Command\CommandString;
use Hypervel\Ssh\Command\ScriptBuilder;
use Hypervel\Ssh\Command\StreamType;
use Hypervel\Ssh\Command\SudoBuilder;
use Hypervel\Ssh\Concurrency\ConnectionLease;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\Exceptions\SudoAuthenticationException;
use Hypervel\Ssh\Terminal\Terminal;
use Hypervel\Ssh\Transfer\DirectorySyncResult;
use Hypervel\Ssh\Transfer\DirectoryUploadResult;
use Hypervel\Ssh\Tunnel\Tunnel;
use SensitiveParameter;
use Throwable;

class Session
{
    protected const SUDO_FAILURE_TAIL_BYTES = 4096;

    protected int $ownerCoroutineId;

    protected bool $disconnected = false;

    public function __construct(
        protected Connection $connection,
        protected OperationContext $context,
        protected ?Closure $release = null,
        protected ?Closure $rateGate = null,
        protected ?ConnectionLease $lease = null,
        protected bool $rateGateAlreadyApplied = false,
    ) {
        $this->ownerCoroutineId = EngineCoroutine::id();
    }

    /**
     * Run a command on the session.
     */
    public function run(
        string $command,
        ?callable $output = null,
        #[SensitiveParameter]
        ?string $input = null,
        array $env = [],
        bool $sudo = false,
        #[SensitiveParameter]
        ?string $sudoPassword = null,
        ?string $sudoUser = null,
        bool $tty = false,
        bool $capture = true,
    ): CommandResult {
        $this->prepareOperation();

        $command = CommandString::withEnvironment($command, $env);

        if ($sudo || $sudoPassword !== null || $sudoUser !== null) {
            $command = CommandString::withSudo($command, $sudoPassword, $sudoUser);
            $input = CommandString::sudoInput($sudoPassword, $input);
        }

        $sudoFailureOutput = '';

        if ($sudoPassword !== null && ! $capture) {
            $outputCallback = $output;
            $output = function (StreamType $stream, string $chunk) use (&$sudoFailureOutput, $outputCallback): void {
                $sudoFailureOutput = substr($sudoFailureOutput . $chunk, -self::SUDO_FAILURE_TAIL_BYTES);

                if ($outputCallback !== null) {
                    $outputCallback($stream, $chunk);
                }
            };
        }

        $result = $this->connection->run($this->context, $command, $output, $input, $tty, $capture);

        if ($sudoPassword !== null
            && $result->failed()
            && CommandString::containsSudoAuthenticationFailure($capture
                ? $result->output() . $result->errorOutput()
                : $sudoFailureOutput)) {
            throw new SudoAuthenticationException($result);
        }

        return $result;
    }

    /**
     * Create a sudo command runner.
     */
    public function sudo(#[SensitiveParameter] ?string $password = null, ?string $user = null, bool $tty = false): SudoBuilder
    {
        $this->ensureOperationAllowed();

        return new SudoBuilder($this, $password, $user, $tty);
    }

    /**
     * Create a shell command builder.
     */
    public function command(string $command): CommandBuilder
    {
        $this->ensureOperationAllowed();

        return new CommandBuilder($this, $command);
    }

    /**
     * Create a script builder.
     */
    public function script(#[SensitiveParameter] string $contents): ScriptBuilder
    {
        $this->ensureOperationAllowed();

        return new ScriptBuilder($this, $contents, $this->connection->remoteTemporaryDirectory());
    }

    /**
     * Use an SFTP handle within this session.
     */
    public function sftp(Closure $callback): mixed
    {
        $this->prepareOperation();

        return $this->connection->sftp($callback);
    }

    /**
     * Upload a local file to a remote path.
     */
    public function upload(
        string $localPath,
        string $remotePath,
        bool $sudo = false,
        ?int $mode = null,
        ?string $owner = null,
        #[SensitiveParameter]
        ?string $sudoPassword = null,
        ?string $sudoUser = null,
    ): int {
        $this->prepareOperation();

        return $this->connection->upload($this->context, $localPath, $remotePath, $sudo, $mode, $owner, $sudoPassword, $sudoUser);
    }

    /**
     * Download a remote file to a local path.
     */
    public function download(string $remotePath, string $localPath): int
    {
        $this->prepareOperation();

        return $this->connection->download($this->context, $remotePath, $localPath);
    }

    /**
     * Upload a local directory to a remote directory.
     */
    public function uploadDirectory(string $localDirectory, string $remoteDirectory): DirectoryUploadResult
    {
        $this->prepareOperation();

        return $this->connection->uploadDirectory($this->context, $localDirectory, $remoteDirectory);
    }

    /**
     * Synchronize a local directory to a remote directory.
     */
    public function sync(string $localDirectory, string $remoteDirectory, bool $delete = false, bool $checksum = false): DirectorySyncResult
    {
        $this->prepareOperation();

        return $this->connection->sync($this->context, $localDirectory, $remoteDirectory, $delete, $checksum);
    }

    /**
     * Dispatch a guarded script success event.
     */
    public function dispatchScriptExecuted(CommandResult $result, float $startedAt): void
    {
        $this->ensureOperationAllowed();

        $this->connection->dispatchScriptExecuted($this->context, $result, $startedAt);
    }

    /**
     * Dispatch a guarded script failure event.
     */
    public function dispatchScriptFailed(Throwable $exception, float $startedAt): void
    {
        $this->ensureOperationAllowed();

        $this->connection->dispatchScriptFailed($this->context, $exception, $startedAt);
    }

    /**
     * Open an interactive terminal.
     *
     * @param null|array<string, string> $environment
     */
    public function terminal(string $term = 'xterm-256color', int $width = 80, int $height = 25, ?array $environment = null): Terminal
    {
        $this->prepareOperation();

        return $this->connection->terminal($this->context, $term, $width, $height, $environment);
    }

    /**
     * Open a direct SSH tunnel stream.
     */
    public function tunnel(string $host, int $port): Tunnel
    {
        $this->prepareOperation();

        return $this->connection->tunnel($this->context, $host, $port);
    }

    /**
     * Disconnect the session.
     */
    public function disconnect(): void
    {
        $this->ensureOwnedByCurrentCoroutine();

        if ($this->disconnected) {
            return;
        }

        $this->disconnected = true;
        $release = $this->release;
        $this->release = null;
        $firstException = null;

        try {
            if ($release !== null) {
                $release();
            } else {
                $this->connection->disconnect();
            }
        } catch (Throwable $exception) {
            $firstException = $exception;
        }

        try {
            $this->connection->dispatchSessionDisconnected($this->context);
        } catch (Throwable $exception) {
            $firstException = Coroutine::preferCancellation($firstException, $exception);
        }

        if ($firstException !== null) {
            throw $firstException;
        }
    }

    /**
     * Ensure this live session is used only by its owning coroutine.
     */
    protected function ensureOwnedByCurrentCoroutine(): void
    {
        if (EngineCoroutine::id() !== $this->ownerCoroutineId) {
            throw new SshException('Live SSH sessions are bound to the coroutine that checked them out. Open a separate session inside each parallel branch.');
        }
    }

    /**
     * Ensure this session has not been disconnected.
     */
    protected function ensureNotDisconnected(): void
    {
        if ($this->disconnected) {
            throw new SshException('The SSH session has been disconnected.');
        }
    }

    /**
     * Ensure this session may perform an operation.
     */
    protected function ensureOperationAllowed(): void
    {
        $this->ensureOwnedByCurrentCoroutine();
        $this->ensureNotDisconnected();
    }

    /**
     * Prepare a rate-governed SSH operation.
     */
    protected function prepareOperation(): void
    {
        $this->ensureOperationAllowed();
        $this->lease?->ensureActive();

        if ($this->rateGateAlreadyApplied) {
            $this->rateGateAlreadyApplied = false;

            return;
        }

        if ($this->rateGate !== null) {
            ($this->rateGate)();
        }

        $this->lease?->ensureActive();
    }

    /**
     * Prevent live SSH sessions from being serialized.
     */
    public function __serialize(): array
    {
        throw new SshException('Live SSH sessions cannot be serialized. Recreate the session inside the job or request that uses it.');
    }
}
