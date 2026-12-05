<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

use Hypervel\Tenancy\Enums\TenantStatus;
use Throwable;

class TenantDataOperationException extends TenancyException
{
    /**
     * Create an exception for a tenant with another data operation in progress.
     */
    public static function alreadyRunning(
        string $tenantKey,
        int $expiresAfter,
    ): self {
        return new self(
            "Tenant [{$tenantKey}] already has an archive, restore, recovery-window, purge, export, or import operation in progress. Wait for or investigate the running or failed job; an abandoned lease expires after {$expiresAfter} seconds.",
        );
    }

    /**
     * Create an exception for dispatch attempted inside a database transaction.
     */
    public static function insideTransaction(string $tenantKey): self
    {
        return new self(
            "Tenant [{$tenantKey}] cannot start a queued data operation while a database transaction is active in this coroutine. Commit or roll back the current database work, then dispatch the operation outside the transaction.",
        );
    }

    /**
     * Create an exception for an invalid archive prefix.
     */
    public static function invalidArchivePath(string $path): self
    {
        return new self(
            "Archive path [{$path}] is not a valid relative prefix. Use a non-empty relative directory without absolute, current-directory, parent-directory, or manifest.json segments.",
        );
    }

    /**
     * Create an exception for an occupied archive prefix.
     */
    public static function archivePathOccupied(
        string $disk,
        string $path,
        string $operationUuid,
    ): self {
        return new self(
            "Archive path [{$path}] on disk [{$disk}] already contains the committed export [{$operationUuid}]. Choose another prefix, or deliberately move or delete that archive before exporting here.",
        );
    }

    /**
     * Create an exception for an archive prefix held by another export.
     */
    public static function exportPathInUse(
        string $disk,
        string $path,
        int $expiresAfter,
    ): self {
        return new self(
            "Archive path [{$path}] on disk [{$disk}] is in use by another export. Wait for that export to finish, choose another prefix, or investigate an abandoned lease after {$expiresAfter} seconds.",
        );
    }

    /**
     * Create an exception for a lost archive-prefix lease.
     */
    public static function exportPathLeaseLost(
        string $operationUuid,
        string $disk,
        string $path,
    ): self {
        return new self(
            "Export [{$operationUuid}] lost its lease for archive path [{$path}] on disk [{$disk}]. Resume or restart it through the owning command so the archive and tenant state are revalidated before a new operation owner is acquired.",
        );
    }

    /**
     * Create an exception for an incompatible incomplete archive.
     */
    public static function incompleteArchiveAtPath(
        string $disk,
        string $path,
        string $group,
        string $reason,
        ?Throwable $previous = null,
    ): self {
        return new self(
            "Archive path [{$path}] on disk [{$disk}] contains incompatible incomplete data for group [{$group}]: {$reason}. Choose another prefix, or deliberately delete the incomplete archive before retrying.",
            previous: $previous,
        );
    }

    /**
     * Create an exception for an invalid committed archive manifest.
     */
    public static function invalidArchiveManifestAtPath(
        string $disk,
        string $path,
        Throwable $previous,
    ): self {
        return new self(
            "Archive path [{$path}] on disk [{$disk}] contains an unreadable or invalid manifest. Move or delete that archive, or choose another prefix before retrying.",
            previous: $previous,
        );
    }

    /**
     * Create an exception for invalid archive state encountered during export.
     */
    public static function invalidExportArchiveState(
        string $operationUuid,
        string $disk,
        string $path,
        string $reason,
        ?Throwable $previous = null,
    ): self {
        return new self(
            "Export [{$operationUuid}] found invalid archive state at path [{$path}] on disk [{$disk}]: {$reason}. Correct the reported state and retry, or restart at a fresh prefix when the existing incomplete output cannot be resumed safely.",
            previous: $previous,
        );
    }

    /**
     * Create an exception for a lost data-operation lease.
     */
    public static function leaseLost(
        string $tenantKey,
        string $operationUuid,
    ): self {
        return new self(
            "Data operation [{$operationUuid}] lost its lease for tenant [{$tenantKey}]. Resume or restart it through the owning command so durable state is revalidated and a new operation owner is acquired.",
        );
    }

    /**
     * Create an exception for an unconfirmed purge dispatch after fencing.
     */
    public static function purgeDispatchFailed(
        string $tenantKey,
        string $operationUuid,
        Throwable $previous,
    ): self {
        return new self(
            "Purge [{$operationUuid}] could not confirm dispatch after committing the destructive fence for tenant [{$tenantKey}]. The tenant is Archived with its recovery window closed, cannot be restored, and remains immediately purgeable. Retry the purge.",
            previous: $previous,
        );
    }

    /**
     * Create an exception for a tenant that is not frozen for export.
     */
    public static function exportNotAllowed(
        string $tenantKey,
        TenantStatus $status,
    ): self {
        return new self(
            "Tenant [{$tenantKey}] has status [{$status->value}] and cannot be exported. Archive the tenant first so its relational data remains frozen for the complete export.",
        );
    }

    /**
     * Create an exception for a missing global dependency target.
     *
     * The label must be the complete formatted declaration label returned by
     * its global-reference or global-morph declaration.
     */
    public static function missingGlobalDependencyTarget(
        string $label,
        string $identity,
    ): self {
        return new self(
            "{$label} references missing target [{$identity}]. Restore or synchronize the missing global row before retrying; to repair the tenant's source reference instead, restore the tenant while its recovery window remains open.",
        );
    }

    /**
     * Create an exception for a tenant that is not eligible for purge.
     */
    public static function purgeNotAllowed(
        string $tenantKey,
        TenantStatus $status,
    ): self {
        return new self(
            "Tenant [{$tenantKey}] has status [{$status->value}] and cannot be purged. Archive the tenant and wait for or close its recovery window, or purge it while it is still provisioning.",
        );
    }

    /**
     * Create an exception for a changed reviewed purge plan.
     */
    public static function purgePlanChanged(
        string $tenantKey,
        ?string $table = null,
    ): TenantPurgePlanChangedException {
        $location = $table === null ? '' : " at table [{$table}]";

        return new TenantPurgePlanChangedException(
            "The purge plan for tenant [{$tenantKey}] changed{$location} after review. Generate and review a fresh purge plan before retrying.",
        );
    }

    /**
     * Create an exception for a missing purge root and audit record.
     */
    public static function purgeStateMissing(
        string $tenantKey,
        string $operationUuid,
    ): self {
        return new self(
            "Purge [{$operationUuid}] found neither tenant [{$tenantKey}] nor its completion record. Restore the missing data from a backup or investigate an out-of-band tenant deletion before retrying.",
        );
    }
}
