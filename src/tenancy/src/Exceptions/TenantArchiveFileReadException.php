<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

use Hypervel\Tenancy\Database\Archive\TenantArchiveFile;
use Throwable;

/**
 * A source or archived file could not be read or verified. Only export
 * retries these failures on the writer to rule out stale references.
 *
 * @internal
 */
class TenantArchiveFileReadException extends TenancyException
{
    /**
     * Identify the original attachment and, on import, its archived copy.
     */
    public static function forFile(TenantArchiveFile $file, string $path, string $reason, ?Throwable $previous = null): self
    {
        $source = "on disk [{$file->disk}] at [{$file->path}]";
        $attachment = $path === $file->path
            ? "Attachment [{$file->name}] {$source}"
            : "Archived attachment [{$file->name}] at [{$path}], originally {$source},";

        return new self("{$attachment} {$reason}.", previous: $previous);
    }
}
