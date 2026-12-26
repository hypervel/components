<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use function array_diff;
use function array_intersect;
use function array_unique;
use function array_values;
use function in_array;
use function sort;

class SchemaTypes
{
    /**
     * Intersect declared types, retaining integer as a subset of number.
     *
     * @param null|list<string> $left
     * @param null|list<string> $right
     * @return null|list<string>
     */
    public static function intersect(?array $left, ?array $right): ?array
    {
        if ($left === null) {
            return self::normalize($right);
        }

        if ($right === null) {
            return self::normalize($left);
        }

        $types = array_values(array_intersect($left, $right));

        if ((in_array('number', $left, true) && in_array('integer', $right, true))
            || (in_array('integer', $left, true) && in_array('number', $right, true))) {
            $types[] = 'integer';
        }

        return self::normalize($types);
    }

    /**
     * Combine alternative kinds without treating an unknown branch as an empty one.
     *
     * @param null|list<string> $left
     * @param null|list<string> $right
     * @return null|list<string>
     */
    public static function union(?array $left, ?array $right): ?array
    {
        return $left === null || $right === null ? null : self::normalize([...$left, ...$right]);
    }

    /**
     * Keep equivalent kind sets stable, with integer included by number.
     *
     * @param null|list<string> $types
     * @return ($types is null ? null : list<string>)
     */
    public static function normalize(?array $types): ?array
    {
        if ($types === null) {
            return null;
        }

        if (in_array('number', $types, true)) {
            $types = array_values(array_diff($types, ['integer']));
        }

        $types = array_values(array_unique($types));
        sort($types, SORT_STRING);

        return $types;
    }
}
