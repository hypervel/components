<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Serialization;

use Hypervel\Yaml\Schema\IntegerParser;

use function explode;
use function is_finite;
use function is_nan;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_pad;
use function str_repeat;
use function str_replace;
use function strlen;
use function strpos;
use function strspn;
use function strtolower;
use function substr;

class FloatFormatter
{
    /**
     * Format a float without relying on process-wide precision or locale.
     */
    public static function format(float $value, ?string $format = null, int $minFractionDigits = 0): string
    {
        if (! is_finite($value)) {
            return is_nan($value) ? '.nan' : ($value < 0 ? '-.inf' : '.inf');
        }

        for ($precision = 1; $precision <= 17; ++$precision) {
            $text = sprintf('%.' . $precision . 'H', $value);

            if ((float) $text === $value) {
                break;
            }
        }

        $text = strtolower($text);

        if (str_contains($text, 'e')) {
            [$mantissa, $exponent] = explode('e', $text);
            $exponent = (int) $exponent;

            if ($format === 'EXP' || $exponent < 0 || $exponent >= 16) {
                return $text;
            }

            $digits = str_replace('.', '', $mantissa);
            $text = str_pad($digits, $exponent + 1 + (int) ($digits[0] === '-'), '0') . '.0';
        }

        $dot = strpos($text, '.');

        if ($dot === false) {
            $dot = strlen($text);
            $text .= '.0';
        }

        if ($format === 'EXP') {
            return self::scientific($text, $dot);
        }

        if ($format === 'TIME') {
            return self::sexagesimal($text);
        }

        $padding = $minFractionDigits - (strlen($text) - $dot - 1);

        return $padding > 0 ? $text . str_repeat('0', $padding) : $text;
    }

    /**
     * Convert round-trip decimal text to explicit scientific notation.
     */
    private static function scientific(string $text, int $dot): string
    {
        $negative = $text[0] === '-';
        $digits = str_replace('.', '', $negative ? substr($text, 1) : $text);
        $leadingZeros = strspn($digits, '0');
        $digits = rtrim(substr($digits, $leadingZeros), '0');
        $exponent = $digits === '' ? 0 : $dot - (int) $negative - $leadingZeros - 1;
        $mantissa = $digits === '' ? '0.0' : $digits[0] . '.' . (substr($digits, 1) ?: '0');

        return ($negative ? '-' : '') . $mantissa . 'e' . ($exponent < 0 ? '' : '+') . $exponent;
    }

    /**
     * Convert integral digits exactly before reattaching the fraction.
     */
    private static function sexagesimal(string $text): string
    {
        [$whole, $fraction] = explode('.', $text);
        $negative = $whole[0] === '-';
        $integer = IntegerParser::parse($negative ? substr($whole, 1) : $whole);
        $components = IntegerParser::format($integer, 60);

        if (! str_contains($components, ':')) {
            $components = '0:' . str_pad($components, 2, '0', STR_PAD_LEFT);
        }

        return ($negative ? '-' : '') . $components . '.' . $fraction;
    }
}
