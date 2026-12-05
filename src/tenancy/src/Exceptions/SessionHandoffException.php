<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

use Throwable;

class SessionHandoffException extends TenancyException
{
    /**
     * Create an exception for a refused session handoff.
     */
    public static function because(
        string $reason,
        ?Throwable $previous = null,
    ): self {
        return new self(
            "Unable to issue session handoff: {$reason}",
            previous: $previous,
        );
    }
}
