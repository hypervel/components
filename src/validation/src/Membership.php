<?php

declare(strict_types=1);

namespace Hypervel\Validation;

use Hypervel\Support\Number;
use Stringable;

use function in_array;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_numeric;
use function is_scalar;
use function is_string;
use function pack;

/**
 * Keep value-membership comparisons consistent across declarations and execution.
 *
 * @internal
 */
class Membership
{
    /**
     * Normalize a membership value without merging false or null with an empty string.
     *
     * @return ($value is null ? null : string)
     */
    public static function normalize(string|int|float|bool|Stringable|null $value): ?string
    {
        return match (true) {
            is_string($value) => $value,
            $value === null => null,
            is_bool($value) => (string) (int) $value,
            is_float($value) => Number::toString($value),
            default => (string) $value,
        };
    }

    /**
     * Build a lookup of comparable values, keeping null separate from string keys.
     *
     * @param array<array-key, mixed> $values
     * @return array{array<int|string, true>, bool}
     */
    public static function lookup(array $values): array
    {
        $lookup = [];
        $hasNull = false;

        foreach ($values as $value) {
            if ($value === null) {
                $hasNull = true;
            } elseif (is_scalar($value) || $value instanceof Stringable) {
                $lookup[self::normalize($value)] = true;
            }
        }

        return [$lookup, $hasNull];
    }

    /**
     * Determine if a value belongs to a prepared membership lookup.
     *
     * @param array<int|string, true> $lookup
     */
    public static function contains(array $lookup, bool $hasNull, mixed $value): bool
    {
        return $value === null
            ? $hasNull
            : (is_scalar($value) || $value instanceof Stringable) && isset($lookup[self::normalize($value)]);
    }

    /**
     * Prepare exact and numeric comparisons for the not_in rule.
     *
     * @param array<array-key, mixed> $parameters
     * @return array{array<int|string, true>, bool, array<string, list<string>>}
     */
    public static function exclusionLookup(array $parameters): array
    {
        [$exact, $hasNull] = self::lookup($parameters);
        $numeric = [];

        foreach ($exact as $key => $_) {
            if (is_numeric($key) && is_finite($number = (float) $key)) {
                $numeric[self::numericKey($number)][] = (string) $key;
            }
        }

        return [$exact, $hasNull, $numeric];
    }

    /**
     * Determine if the exclusion list matches a value or one of its array elements.
     *
     * @param array{array<int|string, true>, bool, array<string, list<string>>} $lookup
     */
    public static function matchesExclusion(array $lookup, mixed $value): bool
    {
        [$exact, $hasNull, $numeric] = $lookup;

        foreach (is_array($value) ? $value : [$value] as $element) {
            if ($element === null && $hasNull) {
                return true;
            }
            if (! is_scalar($element) && ! $element instanceof Stringable) {
                continue;
            }

            $normalized = self::normalize($element);
            if (isset($exact[$normalized])) {
                return true;
            }

            if ($numeric !== [] && is_numeric($normalized) && is_finite($number = (float) $normalized)) {
                // Distinct large integers can share a float. Compare the original strings within the bucket.
                if (in_array($normalized, $numeric[self::numericKey($number)] ?? [], false)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Group numeric candidates by their float representation, treating signed zeros alike.
     */
    private static function numericKey(float $number): string
    {
        return pack('E', $number === 0.0 ? 0.0 : $number);
    }
}
