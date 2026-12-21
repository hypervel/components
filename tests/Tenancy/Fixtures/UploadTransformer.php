<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures;

use Closure;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Filesystem\FilesystemManager;
use Hypervel\Tenancy\Contracts\ArchivesTenantFiles;
use Hypervel\Tenancy\Contracts\UsesTenantExportOperation;
use Hypervel\Tenancy\Database\Archive\TenantArchiveFile;
use Hypervel\Tenancy\Database\Archive\TenantArchiveRowCodec;
use Hypervel\Tenancy\TenancyManager;
use RuntimeException;

use function hash;
use function stream_get_contents;
use function strtoupper;

/** @implements ArchivesTenantFiles<null|string> */
class UploadTransformer implements ArchivesTenantFiles, UsesTenantExportOperation
{
    private string $operationUuid;

    public ?Closure $onDeclaration = null;

    public ?Closure $onWrite = null;

    public ?Closure $onAttach = null;

    /**
     * Create the upload transformer.
     */
    public function __construct(
        private FilesystemManager $storage,
        private TenancyManager $tenancy,
        private TenantArchiveRowCodec $codec,
    ) {
    }

    /**
     * Return the upload projection version.
     */
    public function version(): string
    {
        return '1';
    }

    /**
     * Bind file declarations to the current export.
     */
    public function forExport(string $operationUuid): static
    {
        $copy = clone $this;
        $copy->operationUuid = $operationUuid;

        return $copy;
    }

    /**
     * Omit destination fields from the archive.
     */
    public function export(array $row): array
    {
        unset($row['preview']);

        return $row;
    }

    /**
     * Declare the body and a shared preview.
     */
    public function files(array $row): array
    {
        $size = $this->onDeclaration?->__invoke($row, $this->operationUuid);

        return [
            new TenantArchiveFile('body', 'tenancy-export', $row['files'], $size),
            new TenantArchiveFile('preview', 'tenancy-export', 'empty', 0, strtoupper(hash('sha256', '')), 'sha256'),
        ];
    }

    /**
     * Skip expired uploads.
     */
    public function import(array $row): ?array
    {
        return $row['row'] === 'expired' ? null : $row;
    }

    /**
     * Restore the file on another disk and inline the preview.
     */
    public function restoreFile(array $row, TenantArchiveFile $file, mixed $contents): ?string
    {
        if ($this->tenancy->tenantKey() !== $row['tenant_id'] || $this->tenancy->isBypassed()) {
            throw new RuntimeException('Missing tenant scope.');
        }
        $this->onWrite?->__invoke($file);
        if ($file->name === 'preview') {
            return stream_get_contents($contents);
        }

        $disk = $this->storage->disk('uploads');
        if (! $disk->writeStream($row['id'], $contents) || $disk->size($row['id']) !== $file->size) {
            throw new RuntimeException('Incomplete destination upload.');
        }

        return null;
    }

    /**
     * Attach the file to the destination row.
     */
    public function attachFile(array $row, TenantArchiveFile $file, mixed $target, ConnectionInterface $connection): array
    {
        if ($this->tenancy->tenantKey() !== $row['tenant_id'] || $this->tenancy->isBypassed() || ! $connection->transactionLevel()) {
            throw new RuntimeException('Missing tenant transaction.');
        }

        $this->onAttach?->__invoke($row, $file, $target, $connection);
        if ($file->name === 'preview') {
            $row['preview'] = $this->codec->encodeBinary($target);
        } else {
            $row['files'] = $row['id'];
        }

        return $row;
    }

    /**
     * Return the reconstructed columns.
     */
    public function destinationOwnedFields(array $row): array
    {
        return ['files', 'preview'];
    }

    /**
     * Check the remapped file reference on insert and replay.
     */
    public function ensureDestinationStateIsValid(array $archiveRow, array $destinationRow): void
    {
        if ($destinationRow['files'] !== $archiveRow['id'] || $this->codec->decodeBinary($destinationRow['preview']) !== '') {
            throw new RuntimeException('Unexpected destination projection.');
        }
    }
}
