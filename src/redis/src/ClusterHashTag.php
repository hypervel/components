<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use function strpos;
use function substr;

/**
 * @internal
 */
class ClusterHashTag
{
    /**
     * Return the first brace pair, or an empty string when Redis hashes the whole key.
     */
    public static function extract(string $key): string
    {
        $open = strpos($key, '{');

        if ($open === false) {
            return '';
        }

        $close = strpos($key, '}', $open + 1);

        return $close !== false && $close > $open + 1
            ? substr($key, $open, $close - $open + 1)
            : '';
    }
}
