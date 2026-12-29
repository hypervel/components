<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use function is_int;
use function is_string;

class ProcessId
{
    /**
     * Zero and negative IDs target process groups. posix_kill rejects IDs above the signed 32-bit range.
     */
    public static function parse(mixed $value): ?int
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        $processId = (int) $value;

        return $processId > 0 && $processId <= 2_147_483_647 && (string) $processId === (string) $value
            ? $processId
            : null;
    }
}
