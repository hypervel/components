<?php

declare(strict_types=1);

namespace Hypervel\Session;

use Hypervel\Support\Str;

use function ctype_alnum;
use function is_string;
use function strlen;

final class SessionId
{
    public const int LENGTH = 40;

    /**
     * Generate a new session identifier.
     */
    public static function generate(): string
    {
        return Str::random(self::LENGTH);
    }

    /**
     * Determine if the given session identifier is valid.
     */
    public static function isValid(?string $id): bool
    {
        return is_string($id)
            && strlen($id) === self::LENGTH
            && ctype_alnum($id);
    }
}
