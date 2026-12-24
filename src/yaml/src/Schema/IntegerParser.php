<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema;

use Hypervel\Yaml\BigInteger;

use function abs;
use function array_pop;
use function array_reverse;
use function count;
use function decbin;
use function dechex;
use function decoct;
use function explode;
use function implode;
use function intdiv;
use function is_int;
use function ltrim;
use function max;
use function ord;
use function str_pad;
use function strcmp;
use function strlen;
use function substr;

/**
 * Convert integer spellings after the owning tag has validated their grammar
 * and removed radix prefixes and separators other than sexagesimal colons.
 *
 * @internal
 */
class IntegerParser
{
    private const int LIMB_DIGITS = PHP_INT_SIZE >= 8 ? 9 : 7;

    private const int LIMB_BASE = PHP_INT_SIZE >= 8 ? 1_000_000_000 : 10_000_000;

    /**
     * Parse signed digits without passing large values through a float.
     *
     * @param 10|16|2|8 $base
     */
    public static function parse(string $value, int $base = 10): int|BigInteger
    {
        $negative = $value[0] === '-';
        $digits = ltrim(ltrim($value, '+-'), '0');

        if ($digits === '') {
            return 0;
        }

        if ($base === 10) {
            $limit = $negative ? substr((string) PHP_INT_MIN, 1) : (string) PHP_INT_MAX;
            $signed = $negative ? '-' . $digits : $digits;

            if (strlen($digits) < strlen($limit)
                || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) <= 0)) {
                return (int) $signed;
            }

            return BigInteger::fromString($signed);
        }

        $number = 0;

        for ($offset = 0, $length = strlen($digits); $offset < $length; ++$offset) {
            $character = ord($digits[$offset]);
            $digit = $character <= 57 ? $character - 48 : ($character | 32) - 87;
            self::multiplyAdd($number, $base, $digit);
        }

        if (is_int($number)) {
            return $negative ? -$number : $number;
        }

        return self::parse(($negative ? '-' : '') . self::fromLimbs($number));
    }

    /**
     * Parse signed base-60 components using exact integral arithmetic.
     */
    public static function parseSexagesimal(string $value): int|BigInteger
    {
        $negative = $value[0] === '-';
        $parts = explode(':', ltrim($value, '+-'));
        $number = self::parse($parts[0]);

        if ($number instanceof BigInteger) {
            $number = self::toLimbs($number->toString());
        }

        for ($index = 1, $count = count($parts); $index < $count; ++$index) {
            self::multiplyAdd($number, 60, (int) $parts[$index]);
        }

        if (is_int($number)) {
            return $negative ? -$number : $number;
        }

        return self::parse(($negative ? '-' : '') . self::fromLimbs($number));
    }

    /**
     * Format signed digits, leaving prefixes and tag presentation to callers.
     *
     * @param 10|16|2|60|8 $base
     */
    public static function format(int|BigInteger $value, int $base): string
    {
        $decimal = (string) $value;

        if ($base === 10 || $decimal === '0') {
            return $decimal;
        }

        $negative = $decimal[0] === '-';
        $digits = $negative ? substr($decimal, 1) : $decimal;

        if (is_int($value) && $value !== PHP_INT_MIN && $base !== 60) {
            $magnitude = abs($value);
            $result = match ($base) {
                2 => decbin($magnitude),
                8 => decoct($magnitude),
                16 => dechex($magnitude),
            };

            return ($negative ? '-' : '') . $result;
        }

        $limbs = self::toLimbs($digits);
        $parts = [];

        do {
            $remainder = self::divide($limbs, $base);
            $parts[] = $base === 60 ? (string) $remainder : '0123456789abcdef'[$remainder];
        } while ($limbs !== []);

        $parts = array_reverse($parts);

        if ($base === 60) {
            for ($index = 1, $count = count($parts); $index < $count; ++$index) {
                $parts[$index] = str_pad($parts[$index], 2, '0', STR_PAD_LEFT);
            }
        }

        return ($negative ? '-' : '') . implode($base === 60 ? ':' : '', $parts);
    }

    /**
     * Accumulate one digit, promoting to decimal limbs only on native overflow.
     *
     * @param int|non-empty-list<int> $number
     */
    private static function multiplyAdd(int|array &$number, int $base, int $digit): void
    {
        if (is_int($number)) {
            if ($number <= intdiv(PHP_INT_MAX - $digit, $base)) {
                $number = $number * $base + $digit;

                return;
            }

            $number = self::toLimbs((string) $number);
        }

        $carry = $digit;

        foreach ($number as &$limb) {
            $product = $limb * $base + $carry;
            $limb = $product % self::LIMB_BASE;
            $carry = intdiv($product, self::LIMB_BASE);
        }

        if ($carry !== 0) {
            $number[] = $carry;
        }
    }

    /**
     * Split unsigned decimal digits into little-endian limbs.
     *
     * @return non-empty-list<int>
     */
    private static function toLimbs(string $digits): array
    {
        $limbs = [];
        $end = strlen($digits);

        do {
            $start = max(0, $end - self::LIMB_DIGITS);
            $limbs[] = (int) substr($digits, $start, $end - $start);
            $end -= self::LIMB_DIGITS;
        } while ($end > 0);

        return $limbs;
    }

    /**
     * Join decimal limbs without rounding or redundant leading zeros.
     *
     * @param non-empty-list<int> $limbs
     */
    private static function fromLimbs(array $limbs): string
    {
        $index = count($limbs) - 1;
        $digits = (string) $limbs[$index];

        for (--$index; $index >= 0; --$index) {
            $digits .= str_pad((string) $limbs[$index], self::LIMB_DIGITS, '0', STR_PAD_LEFT);
        }

        return $digits;
    }

    /**
     * Divide decimal limbs by a small base and return the remainder.
     *
     * @param list<int> $limbs
     */
    private static function divide(array &$limbs, int $base): int
    {
        $remainder = 0;

        for ($index = count($limbs) - 1; $index >= 0; --$index) {
            $dividend = $remainder * self::LIMB_BASE + $limbs[$index];
            $limbs[$index] = intdiv($dividend, $base); // @phpstan-ignore parameterByRef.type (Only existing list indexes are replaced.)
            $remainder = $dividend % $base;
        }

        while ($limbs !== [] && $limbs[count($limbs) - 1] === 0) {
            array_pop($limbs); // @phpstan-ignore parameterByRef.type (Removing the final element preserves the list.)
        }

        return $remainder;
    }
}
