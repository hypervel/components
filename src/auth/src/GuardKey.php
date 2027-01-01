<?php

declare(strict_types=1);

namespace Hypervel\Auth;

use function rawurlencode;
use function str_replace;

/** @internal */
final class GuardKey
{
    public static function segment(string $guard): string
    {
        // Session paths split on dots. Encode literal percent signs before escaping dots.
        return str_replace('.', '%2E', rawurlencode($guard));
    }

    public static function passwordHash(string $guard): string
    {
        return 'password_hash_' . self::segment($guard);
    }
}
