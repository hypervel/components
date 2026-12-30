<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use function is_int;
use function is_string;

/** @internal */
final class Counter
{
    public static function increment(mixed $current, int $amount): int|false
    {
        if (! is_int($current)) {
            if (! is_string($current) || (string) (int) $current !== $current) {
                return false;
            }

            $current = (int) $current;
        }

        $result = $current + $amount;

        // @phpstan-ignore function.alreadyNarrowedType (PHP promotes overflowing integer sums to float.)
        return is_int($result) ? $result : false;
    }
}
