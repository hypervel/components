<?php

declare(strict_types=1);

namespace Hypervel\Jwt;

use InvalidArgumentException;

/** @internal */
final class JwtLifetime
{
    public static function validateTokenTtl(?int $minutes): void
    {
        if ($minutes !== null && $minutes <= 0) {
            throw new InvalidArgumentException('jwt.ttl must be positive minutes or null for no expiration.');
        }
    }

    public static function validateRefreshWindow(?int $minutes, int $leeway): void
    {
        if ($minutes !== null && $minutes < 0) {
            throw new InvalidArgumentException('jwt.refresh_ttl must be nonnegative minutes or null for unlimited refresh.');
        }

        if ($leeway < 0) {
            throw new InvalidArgumentException('jwt.leeway must be nonnegative seconds.');
        }
    }
}
