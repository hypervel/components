<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Testing;

use Closure;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Process\FakeProcessResult;
use Hypervel\Ssh\Command\StreamType;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\Contracts\Driver;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Rsync\Rsync;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;
use PHPUnit\Framework\Assert as PHPUnit;
use RuntimeException;

use function is_string;

class SshFake implements Driver
{
    /**
     * @var array<string, Closure>
     */
    protected array $handlers = [];

    /**
     * @var array<int, array{0: RecordedCommand, 1: CommandResult}>
     */
    protected array $commands = [];

    /**
     * @var array<int, array{target: string, local: string, remote: string}>
     */
    protected array $uploads = [];

    /**
     * @var array<int, array{target: string, remote: string, local: string}>
     */
    protected array $downloads = [];

    /**
     * @var array<int, array{target: string, local: string, remote: string}>
     */
    protected array $directoryUploads = [];

    /**
     * @var array<int, array{target: string, local: string, remote: string, delete: bool, checksum: bool}>
     */
    protected array $syncs = [];

    /**
     * @var array<int, array{target: string, operation: Rsync}>
     */
    protected array $rsyncs = [];

    protected bool $preventStrayCommands = false;

    protected int $sftpScopes = 0;

    protected ?FakeSftpFilesystem $filesystem = null;

    /**
     * @param null|array<string, Closure|CommandResult>|Closure $handlers
     */
    public function __construct(
        array|Closure|null $handlers = null,
        protected ?Dispatcher $events = null,
        protected int $transferBufferSize = 262144,
        protected string $remoteTemporaryDirectory = '/tmp',
    ) {
        $this->fake($handlers);
    }

    /**
     * Configure fake command handlers.
     *
     * On the shared fake, these handlers affect every later SSH command.
     *
     * @param null|array<string, Closure|CommandResult>|Closure $handlers
     */
    #[TestsOnly(whenShared: true)]
    public function fake(array|Closure|null $handlers = null): static
    {
        if ($handlers === null) {
            $this->handlers = ['*' => fn () => CommandResult::success()];

            return $this;
        }

        if ($handlers instanceof Closure) {
            $this->handlers = ['*' => $handlers];

            return $this;
        }

        foreach ($handlers as $command => $handler) {
            $this->handlers[$command] = $handler instanceof Closure
                ? $handler
                : fn () => $handler;
        }

        return $this;
    }

    /**
     * Connect to a fake SSH target.
     */
    public function connect(
        PendingConnection $connection,
        OperationContext $context,
        ?float $connectTimeout = null,
        ?float $authTimeout = null,
    ): Connection {
        return new FakeConnection(
            fake: $this,
            pendingConnection: $connection,
            events: $this->events,
            transferBufferSize: $this->transferBufferSize,
            remoteTemporaryDirectory: $this->remoteTemporaryDirectory,
        );
    }

    /**
     * Run a fake command.
     */
    public function runCommand(
        PendingConnection $connection,
        string $command,
        ?callable $output = null,
        bool $capture = true,
    ): CommandResult {
        $recorded = new RecordedCommand($connection->targetIdentity(), $command);
        $handler = $this->handlerFor($command);

        if ($handler === null) {
            if ($this->preventStrayCommands) {
                throw new RuntimeException("Attempted SSH command [{$command}] without a matching fake.");
            }

            $handler = fn () => CommandResult::success(command: $command);
        }

        $result = $handler($recorded);
        $result = $result instanceof CommandResult ? $result : CommandResult::success(command: $command);

        if ($output !== null) {
            if ($result->output() !== '') {
                $output(StreamType::Stdout, $result->output());
            }

            if ($result->errorOutput() !== '') {
                $output(StreamType::Stderr, $result->errorOutput());
            }
        }

        if (! $capture) {
            $result = new CommandResult(
                exitCode: $result->exitCode(),
                command: $result->command() ?? $command,
            );
        }

        $this->commands[] = [$recorded, $result];

        return $result;
    }

    /**
     * Record a fake upload.
     */
    public function recordUpload(PendingConnection $connection, string $localPath, string $remotePath): void
    {
        $this->uploads[] = [
            'target' => $connection->host(),
            'local' => $localPath,
            'remote' => $remotePath,
        ];
    }

    /**
     * Record a fake download.
     */
    public function recordDownload(PendingConnection $connection, string $remotePath, string $localPath): void
    {
        $this->downloads[] = [
            'target' => $connection->host(),
            'remote' => $remotePath,
            'local' => $localPath,
        ];
    }

    /**
     * Record a fake directory upload.
     */
    public function recordDirectoryUpload(PendingConnection $connection, string $localDirectory, string $remoteDirectory): void
    {
        $this->directoryUploads[] = [
            'target' => $connection->host(),
            'local' => $localDirectory,
            'remote' => $remoteDirectory,
        ];
    }

    /**
     * Record a fake directory sync.
     */
    public function recordSync(PendingConnection $connection, string $localDirectory, string $remoteDirectory, bool $delete, bool $checksum): void
    {
        $this->syncs[] = [
            'target' => $connection->host(),
            'local' => $localDirectory,
            'remote' => $remoteDirectory,
            'delete' => $delete,
            'checksum' => $checksum,
        ];
    }

    /**
     * Use a scoped fake SFTP handle.
     */
    public function sftp(PendingConnection $connection, Closure $callback): mixed
    {
        ++$this->sftpScopes;
        $sftp = ($this->filesystem ??= new FakeSftpFilesystem)
            ->open($connection, $this->remoteTemporaryDirectory);

        try {
            return $callback($sftp);
        } finally {
            $sftp->close();
        }
    }

    /**
     * Record a fake rsync operation.
     */
    public function recordRsync(PendingConnection $connection, Rsync $rsync): FakeProcessResult
    {
        $this->rsyncs[] = [
            'target' => $connection->host(),
            'operation' => $rsync,
        ];

        return new FakeProcessResult(output: 'sent 0 bytes');
    }

    /**
     * Prevent commands without matching fake handlers.
     *
     * On the shared fake, this setting affects every later SSH command.
     */
    #[TestsOnly(whenShared: true)]
    public function preventStrayCommands(bool $prevent = true): static
    {
        $this->preventStrayCommands = $prevent;

        return $this;
    }

    /**
     * Assert that a command was run.
     */
    public function assertRan(Closure|string $callback): static
    {
        $callback = is_string($callback) ? fn (RecordedCommand $command): bool => $command->command === $callback : $callback;

        PHPUnit::assertTrue(
            (new Collection($this->commands))->filter(fn (array $pair): bool => $callback($pair[0], $pair[1]))->count() > 0,
            'An expected SSH command was not run.',
        );

        return $this;
    }

    /**
     * Assert that a command was run a number of times.
     */
    public function assertRanTimes(Closure|string $callback, int $times = 1): static
    {
        $callback = is_string($callback) ? fn (RecordedCommand $command): bool => $command->command === $callback : $callback;
        $count = (new Collection($this->commands))->filter(fn (array $pair): bool => $callback($pair[0], $pair[1]))->count();

        PHPUnit::assertSame($times, $count, "An expected SSH command ran {$count} times instead of {$times} times.");

        return $this;
    }

    /**
     * Assert that a command was not run.
     */
    public function assertDidntRun(Closure|string $callback): static
    {
        $callback = is_string($callback) ? fn (RecordedCommand $command): bool => $command->command === $callback : $callback;

        PHPUnit::assertSame(
            0,
            (new Collection($this->commands))->filter(fn (array $pair): bool => $callback($pair[0], $pair[1]))->count(),
            'An unexpected SSH command was run.',
        );

        return $this;
    }

    /**
     * Assert that no commands or transfers were run.
     */
    public function assertNothingRan(): static
    {
        PHPUnit::assertEmpty($this->commands, 'An unexpected SSH command was run.');
        PHPUnit::assertEmpty($this->uploads, 'An unexpected SSH upload was run.');
        PHPUnit::assertEmpty($this->downloads, 'An unexpected SSH download was run.');
        PHPUnit::assertEmpty($this->directoryUploads, 'An unexpected SSH directory upload was run.');
        PHPUnit::assertEmpty($this->syncs, 'An unexpected SSH directory sync was run.');
        PHPUnit::assertEmpty($this->rsyncs, 'An unexpected SSH rsync operation was run.');
        PHPUnit::assertSame(0, $this->sftpScopes, 'An unexpected SSH SFTP operation was run.');

        return $this;
    }

    /**
     * Assert that an upload was recorded.
     */
    public function assertUploaded(string $localPath, string $remotePath): static
    {
        PHPUnit::assertTrue(
            (new Collection($this->uploads))->contains(fn (array $upload): bool => $upload['local'] === $localPath && $upload['remote'] === $remotePath),
            'An expected SSH upload was not run.',
        );

        return $this;
    }

    /**
     * Assert that a download was recorded.
     */
    public function assertDownloaded(string $remotePath, string $localPath): static
    {
        PHPUnit::assertTrue(
            $this->hasMatchingDownload($remotePath, $localPath),
            'An expected SSH download was not run.',
        );

        return $this;
    }

    /**
     * Assert that a download was not recorded.
     */
    public function assertDidntDownload(string $remotePath, string $localPath): static
    {
        PHPUnit::assertFalse(
            $this->hasMatchingDownload($remotePath, $localPath),
            'An unexpected SSH download was run.',
        );

        return $this;
    }

    /**
     * Assert that a directory upload was recorded.
     */
    public function assertUploadedDirectory(string $localDirectory, string $remoteDirectory): static
    {
        PHPUnit::assertTrue(
            (new Collection($this->directoryUploads))->contains(fn (array $upload): bool => $upload['local'] === $localDirectory && $upload['remote'] === $remoteDirectory),
            'An expected SSH directory upload was not run.',
        );

        return $this;
    }

    /**
     * Assert that a directory sync was recorded.
     */
    public function assertSyncedTo(string $localDirectory, string $remoteDirectory): static
    {
        PHPUnit::assertTrue(
            (new Collection($this->syncs))->contains(fn (array $sync): bool => $sync['local'] === $localDirectory && $sync['remote'] === $remoteDirectory),
            'An expected SSH directory sync was not run.',
        );

        return $this;
    }

    /**
     * Assert that an rsync operation was recorded.
     */
    public function assertRsyncRan(Closure $callback): static
    {
        PHPUnit::assertTrue(
            (new Collection($this->rsyncs))->contains(fn (array $rsync): bool => $callback($rsync['operation'], $rsync['target'])),
            'An expected SSH rsync operation was not run.',
        );

        return $this;
    }

    /**
     * Determine whether a matching download was recorded.
     */
    protected function hasMatchingDownload(string $remotePath, string $localPath): bool
    {
        return (new Collection($this->downloads))
            ->contains(fn (array $download): bool => $download['remote'] === $remotePath && $download['local'] === $localPath);
    }

    /**
     * Get the fake handler for a command.
     */
    protected function handlerFor(string $command): ?Closure
    {
        return $this->handlers[$command] ?? $this->handlers['*'] ?? null;
    }
}
