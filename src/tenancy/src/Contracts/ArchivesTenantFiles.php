<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

use Hypervel\Database\ConnectionInterface;
use Hypervel\Tenancy\Database\Archive\TenantArchiveFile;

/**
 * @template TTarget
 */
interface ArchivesTenantFiles extends TenantTableTransformer
{
    /**
     * Declare the named attachments of one exported row.
     *
     * @param array<string, mixed> $row
     * @return list<TenantArchiveFile>
     */
    public function files(array $row): array;

    /**
     * Stage a verified file outside the insert transaction.
     *
     * @param array<string, mixed> $row
     * @param resource $contents
     * @return TTarget
     */
    public function restoreFile(array $row, TenantArchiveFile $file, mixed $contents): mixed;

    /**
     * Attach the staged file and return the updated row in the insert transaction.
     *
     * @param array<string, mixed> $row
     * @param TTarget $target
     * @return array<string, mixed>
     */
    public function attachFile(array $row, TenantArchiveFile $file, mixed $target, ConnectionInterface $connection): array;
}
