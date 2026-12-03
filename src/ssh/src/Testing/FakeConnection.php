<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Testing;

use Closure;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Ssh\Command\SudoInput;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Sftp\Sftp;
use Hypervel\Ssh\Transfer\DirectorySyncResult;
use Hypervel\Ssh\Transfer\DirectoryUploadResult;
use Hypervel\Ssh\Transfer\Uploader;
use SensitiveParameter;

class FakeConnection extends Connection
{
    public function __construct(
        protected SshFake $fake,
        protected PendingConnection $pendingConnection,
        ?Dispatcher $events = null,
        int $transferBufferSize = 262144,
        string $remoteTemporaryDirectory = '/tmp',
    ) {
        parent::__construct(
            session: true,
            target: $pendingConnection->targetIdentity(),
            transferBufferSize: $transferBufferSize,
            remoteTemporaryDirectory: $remoteTemporaryDirectory,
            events: $events,
        );
    }

    /**
     * Run a fake SSH command.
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
        return $this->fake->runCommand($this->pendingConnection, $command, $output, $capture);
    }

    /**
     * Use a scoped fake SFTP handle.
     */
    public function sftp(Closure $callback): mixed
    {
        return $this->fake->sftp($this->pendingConnection, $callback);
    }

    /**
     * Upload a local file to the fake target.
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
        $bytes = parent::upload($context, $localPath, $remotePath, $sudo, $mode, $owner, $sudoPassword, $sudoUser);
        $this->fake->recordUpload($this->pendingConnection, $localPath, $remotePath);

        return $bytes;
    }

    /**
     * Upload directly to the final fake path for a sudo transfer.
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
        // The fake models the public filesystem result without interpreting a transport-internal install command.
        return (new Uploader($sftp, $this->transferBufferSize))->upload(
            $localPath,
            $remotePath,
            mode: $this->resolveUploadMode($localPath, $mode),
        );
    }

    /**
     * Download a remote file from the fake target.
     */
    public function download(OperationContext $context, string $remotePath, string $localPath): int
    {
        $bytes = parent::download($context, $remotePath, $localPath);
        $this->fake->recordDownload($this->pendingConnection, $remotePath, $localPath);

        return $bytes;
    }

    /**
     * Upload a local directory to the fake target.
     */
    public function uploadDirectory(OperationContext $context, string $localDirectory, string $remoteDirectory): DirectoryUploadResult
    {
        $result = parent::uploadDirectory($context, $localDirectory, $remoteDirectory);
        $this->fake->recordDirectoryUpload($this->pendingConnection, $localDirectory, $remoteDirectory);

        return $result;
    }

    /**
     * Synchronize a local directory to the fake target.
     */
    public function sync(OperationContext $context, string $localDirectory, string $remoteDirectory, bool $delete = false, bool $checksum = false): DirectorySyncResult
    {
        $result = parent::sync($context, $localDirectory, $remoteDirectory, $delete, $checksum);
        $this->fake->recordSync($this->pendingConnection, $localDirectory, $remoteDirectory, $delete, $checksum);

        return $result;
    }

    /**
     * Disconnect the fake connection.
     */
    public function disconnect(): void
    {
    }

    /**
     * Determine if the fake connection is alive.
     */
    public function isAlive(OperationContext $context, float $timeout): bool
    {
        return true;
    }
}
