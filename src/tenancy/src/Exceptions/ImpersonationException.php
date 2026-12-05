<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

use Throwable;

class ImpersonationException extends TenancyException
{
    /**
     * Create an exception when no tenant impersonation is active.
     */
    public static function notActive(): self
    {
        return new self('No tenant impersonation is active.');
    }

    /**
     * Create an exception for a refused impersonation.
     */
    public static function because(
        string $reason,
        ?Throwable $previous = null,
    ): self {
        return new self(
            "Unable to issue impersonation: {$reason}",
            previous: $previous,
        );
    }
}
