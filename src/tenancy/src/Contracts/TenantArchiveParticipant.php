<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

use Closure;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Database\Archive\TenantArchiveDatasetChunk;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantArchiveResult;

interface TenantArchiveParticipant
{
    public const string TAG = 'tenancy.archive-participants';

    /**
     * Return the stable name of this independent dataset.
     */
    public function key(): string;

    /**
     * Return the format version written by this participant.
     */
    public function version(): int;

    /**
     * Check compatibility without modifying the proposed destination.
     */
    public function validateImport(Model&Tenant $tenant, TenantArchiveManifest $manifest): void;

    /**
     * Refuse a new import if it could overwrite existing external data.
     */
    public function ensureDestinationIsEmpty(Model&Tenant $tenant): void;

    /**
     * Resume after the last committed chunk. Stop when the writer returns false.
     *
     * @param null|array<string, mixed> $cursor
     * @param Closure(TenantArchiveDatasetChunk): bool $write
     */
    public function export(Model&Tenant $tenant, string $operationUuid, ?array $cursor, Closure $write): TenantArchiveResult;

    /**
     * Restore one verified chunk idempotently. Only completion advances the cursor.
     *
     * @param array<string, mixed> $metadata
     * @param resource $contents a rewound stream valid until this call returns
     */
    public function import(Model&Tenant $tenant, TenantArchiveManifest $manifest, array $metadata, mixed $contents): TenantArchiveResult;

    /**
     * Remove one bounded batch of work owned by the abandoned import.
     */
    public function discard(Model&Tenant $tenant, string $manifestHash): TenantArchiveResult;
}
