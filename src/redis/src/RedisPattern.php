<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use function addcslashes;

/**
 * @internal
 */
class RedisPattern
{
    /**
     * Escape a literal part of a Redis glob pattern.
     */
    public static function escape(string $value): string
    {
        return addcslashes($value, '\*?[');
    }
}
