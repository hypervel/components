<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

use Throwable;

class TenantImportException extends TenancyException
{
    /**
     * Create an exception for an invalid archive.
     */
    public static function invalidArchive(string $reason, ?Throwable $previous = null): self
    {
        return new self("The tenant archive cannot be imported: {$reason}. Re-export it with a compatible package and schema, then retry.", previous: $previous);
    }

    /**
     * Report a statement that cannot fit even in a batch of one.
     */
    public static function packetTooLarge(string $table, string $operation, int $bytes, int $limit): self
    {
        return new self("Tenant import {$operation} for [{$table}] requires at least {$bytes} bytes. The destination packet must be smaller than {$limit} bytes. Raise max_allowed_packet, reconnect the workers and retry the same archive.");
    }

    /**
     * Create an exception for an unknown platform-domain key.
     */
    public static function unknownPlatformDomain(string $key): self
    {
        return new self("The tenant archive references platform domain [{$key}], which is not configured in this environment. Configure the matching tenancy.domains.platform_domains entry or remove that platform surface before exporting, then retry.");
    }

    /**
     * Create an exception for an invalid archive-owned slug.
     */
    public static function invalidSlug(string $slug, string $reason): self
    {
        return new self("Tenant slug [{$slug}] cannot be imported because {$reason}. Adjust the destination reserved-slug configuration, or rename the tenant at the source and export a new archive.");
    }

    /**
     * Create an exception for a conflicting destination slug.
     */
    public static function slugConflict(string $slug): self
    {
        return new self("Tenant slug [{$slug}] is already in use in this environment. Rename the conflicting destination tenant, or rename the tenant at the source and export a new archive.");
    }

    /**
     * Create an exception for an occupied or changed storage destination.
     */
    public static function destinationConflict(string $disk): self
    {
        return new self("Cannot claim the tenant root on disk [{$disk}]. Use an absent root for a new import and keep the same disk configuration through activation or cleanup.");
    }

    /**
     * Create an exception for an occupied target key.
     */
    public static function targetExists(string $tenantKey): self
    {
        return new self("Tenant key [{$tenantKey}] is already in use by a non-resumable tenant. Purge that tenant or import under an absent preserved key.");
    }

    /**
     * Create an exception for an import shell that changed unexpectedly.
     */
    public static function staleShellChanged(string $tenantKey): self
    {
        return new self("Tenant import shell [{$tenantKey}] no longer matches the lifecycle state or manifest provenance expected by this import. Inspect its lifecycle state and manifest provenance before retrying the import.");
    }
}
