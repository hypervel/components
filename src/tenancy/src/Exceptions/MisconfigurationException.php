<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

use Throwable;

class MisconfigurationException extends TenancyException
{
    /**
     * Create an exception for invalid tenancy configuration.
     */
    public static function because(
        string $reason,
        ?Throwable $previous = null,
    ): self {
        return new self(
            "Tenancy is misconfigured: {$reason}",
            previous: $previous,
        );
    }
}
