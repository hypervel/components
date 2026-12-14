<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema;

use OverflowException;

use function explode;
use function is_finite;
use function ltrim;

/**
 * Convert finite float spellings after the owning tag validates their grammar
 * and removes numeric separators.
 *
 * @internal
 */
class FloatParser
{
    /**
     * Parse a decimal without silently accepting overflow as infinity.
     */
    public static function parse(string $value): float
    {
        $number = (float) $value;

        if (! is_finite($number)) {
            throw new OverflowException('The YAML float exceeds the finite PHP float range.');
        }

        return $number;
    }

    /**
     * Combine exact base-60 integral digits with the fraction before rounding.
     */
    public static function parseSexagesimal(string $value): float
    {
        $negative = $value[0] === '-';
        [$integral, $fraction] = explode('.', ltrim($value, '+-'), 2);
        $integral = IntegerParser::parseSexagesimal($integral);

        return self::parse(($negative ? '-' : '') . $integral . '.' . $fraction);
    }
}
