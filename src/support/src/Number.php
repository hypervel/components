<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use NumberFormatter;
use RuntimeException;

use function abs;
use function count;
use function ctype_digit;
use function debug_backtrace;
use function end;
use function extension_loaded;
use function filter_var;
use function floor;
use function is_finite;
use function is_float;
use function is_int;
use function is_nan;
use function is_null;
use function is_numeric;
use function is_string;
use function log10;
use function ltrim;
use function max;
use function min;
use function sprintf;
use function stripos;
use function substr;
use function trim;

class Number
{
    use Macroable;

    /**
     * The largest scientific-notation exponent expanded by default.
     */
    public const int MAX_EXPONENT = 1000;

    /**
     * The default locale.
     */
    protected const string DEFAULT_LOCALE = 'en';

    /**
     * The default currency.
     */
    protected const string DEFAULT_CURRENCY = 'USD';

    /**
     * Context key for the per-request locale override.
     */
    public const string LOCALE_CONTEXT_KEY = '__support.number.locale';

    /**
     * Context key for the per-request currency override.
     */
    public const string CURRENCY_CONTEXT_KEY = '__support.number.currency';

    /**
     * Context key prefix for the current coroutine's number formatters.
     */
    protected const string FORMATTER_CONTEXT_KEY_PREFIX = '__support.number.formatter.';

    /**
     * Context key prefix for the current coroutine's currency formatters.
     */
    protected const string CURRENCY_FORMATTER_CONTEXT_KEY_PREFIX = '__support.number.currency_formatter.';

    /**
     * The current default locale.
     */
    protected static string $locale = self::DEFAULT_LOCALE;

    /**
     * The current default currency.
     */
    protected static string $currency = self::DEFAULT_CURRENCY;

    /**
     * Format the given number according to the current locale.
     */
    public static function format(float|int $number, ?int $precision = null, ?int $maxPrecision = null, ?string $locale = null): false|string
    {
        static::ensureIntlExtensionIsInstalled();

        $formatter = static::formatter(
            $locale ?? static::defaultLocale(),
            NumberFormatter::DECIMAL,
            is_null($maxPrecision) ? $precision : null,
            $maxPrecision
        );

        return $formatter->format(static::withoutNegativeZero($number, $formatter->format(...)));
    }

    /**
     * Convert a float to an integer only if its value is exactly representable.
     *
     * PHP's integer filter rounds native floats to display precision before checking them.
     *
     * @internal
     */
    public static function tryConvertFloatToInteger(float $value): ?int
    {
        return $value === floor($value) && $value >= PHP_INT_MIN && $value < -(float) PHP_INT_MIN
            ? (int) $value
            : null;
    }

    /**
     * Cast a float to an integer, saturating finite overflow at the platform limits.
     *
     * PHP 8.5 warns when casting nonfinite or out-of-range floats directly.
     *
     * @internal
     */
    public static function castFloatToInteger(float $value): int
    {
        return match (true) {
            ! is_finite($value) => 0,
            $value >= PHP_INT_MAX => PHP_INT_MAX,
            $value <= PHP_INT_MIN => PHP_INT_MIN,
            default => (int) $value,
        };
    }

    /**
     * Convert a number to a non-localized string without rounding to PHP's display precision.
     *
     * @internal
     */
    public static function toString(int|float|string $number): string
    {
        if (! is_float($number)) {
            return (string) $number;
        }

        if (is_finite($number)) {
            // Precision -1 selects PHP's shortest round-trip form without consulting the
            // precision or serialize_precision settings, and %h ignores the numeric locale.
            return sprintf('%.*h', -1, $number);
        }

        // Keep non-finite values printable so each consumer retains its own rejection policy.
        return is_nan($number) ? 'NAN' : ($number > 0 ? 'INF' : '-INF');
    }

    /**
     * Get the exponent of a numeric string written in scientific notation.
     *
     * @internal
     */
    public static function exponent(string $number): ?int
    {
        if (! is_numeric($number) || ($position = stripos($number, 'e')) === false) {
            return null;
        }

        return (int) substr($number, $position + 1);
    }

    /**
     * Determine if a numeric string exceeds the default scientific-notation exponent range.
     *
     * @internal
     */
    public static function exceedsMaxExponent(string $number): bool
    {
        $exponent = static::exponent($number);

        return $exponent !== null && ($exponent > static::MAX_EXPONENT || $exponent < -static::MAX_EXPONENT);
    }

    /**
     * Parse the given string according to the specified format type.
     */
    public static function parse(string $string, ?int $type = NumberFormatter::TYPE_DOUBLE, ?string $locale = null): int|float|false
    {
        static::ensureIntlExtensionIsInstalled();

        $formatter = static::formatter($locale ?? static::defaultLocale(), NumberFormatter::DECIMAL);

        return $formatter->parse($string, $type ?? NumberFormatter::TYPE_DOUBLE);
    }

    /**
     * Accept nonnegative integers and decimal digit strings without rounding or overflow.
     *
     * @return null|int<0, max>
     */
    public static function tryParseNonNegativeInteger(mixed $value): ?int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = filter_var(ltrim($value, '0') ?: '0', FILTER_VALIDATE_INT);
        }

        return is_int($value) && $value >= 0 ? $value : null;
    }

    /**
     * Parse a string into an integer according to the specified locale.
     */
    public static function parseInt(string $string, ?string $locale = null): int|false
    {
        $parsed = self::parse($string, NumberFormatter::TYPE_INT64, $locale);

        // On 32-bit PHP, intl returns a float for values outside the native integer range.
        return is_int($parsed) ? $parsed : false;
    }

    /**
     * Parse a string into a float according to the specified locale.
     */
    public static function parseFloat(string $string, ?string $locale = null): float|false
    {
        return self::parse($string, NumberFormatter::TYPE_DOUBLE, $locale);
    }

    /**
     * Spell out the given number in the given locale.
     */
    public static function spell(float|int $number, ?string $locale = null, ?int $after = null, ?int $until = null): false|string
    {
        static::ensureIntlExtensionIsInstalled();

        if (! is_null($after) && $number <= $after) {
            return static::format($number, locale: $locale);
        }

        if (! is_null($until) && $number >= $until) {
            return static::format($number, locale: $locale);
        }

        $formatter = static::formatter($locale ?? static::defaultLocale(), NumberFormatter::SPELLOUT);

        return $formatter->format($number);
    }

    /**
     * Convert the given number to ordinal form.
     */
    public static function ordinal(float|int $number, ?string $locale = null): false|string
    {
        static::ensureIntlExtensionIsInstalled();

        $formatter = static::formatter($locale ?? static::defaultLocale(), NumberFormatter::ORDINAL);

        return $formatter->format($number);
    }

    /**
     * Spell out the given number in the given locale in ordinal form.
     */
    public static function spellOrdinal(float|int $number, ?string $locale = null): false|string
    {
        static::ensureIntlExtensionIsInstalled();

        $formatter = static::formatter(
            $locale ?? static::defaultLocale(),
            NumberFormatter::SPELLOUT,
            ordinal: true
        );

        return $formatter->format($number);
    }

    /**
     * Convert the given number to its percentage equivalent.
     */
    public static function percentage(float|int $number, int $precision = 0, ?int $maxPrecision = null, ?string $locale = null): false|string
    {
        static::ensureIntlExtensionIsInstalled();

        $formatter = static::formatter(
            $locale ?? static::defaultLocale(),
            NumberFormatter::PERCENT,
            is_null($maxPrecision) ? $precision : null,
            $maxPrecision
        );

        return $formatter->format(static::withoutNegativeZero($number / 100, $formatter->format(...)));
    }

    /**
     * Convert the given number to its currency equivalent.
     */
    public static function currency(float|int $number, string $in = '', ?string $locale = null, ?int $precision = null): false|string
    {
        static::ensureIntlExtensionIsInstalled();

        $locale ??= static::defaultLocale();
        $currency = ! empty($in) ? $in : static::defaultCurrency();
        $key = self::CURRENCY_FORMATTER_CONTEXT_KEY_PREFIX . $locale . '|' . ($precision ?? '-') . '|' . $currency;

        $formatter = CoroutineContext::get($key);

        if ($formatter === null) {
            $formatter = static::newFormatter($locale, NumberFormatter::CURRENCY, $precision);

            // Codes that cannot be set on the formatter can still be formatted individually.
            if (! $formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency)) {
                return $formatter->formatCurrency(
                    static::withoutNegativeZero($number, fn ($number) => $formatter->formatCurrency($number, $currency)),
                    $currency,
                );
            }

            static::rememberFormatter($key, $formatter);
        }

        return $formatter->format(static::withoutNegativeZero($number, $formatter->format(...)));
    }

    /**
     * Convert the given number to its file size equivalent.
     */
    public static function fileSize(float|int $bytes, int $precision = 0, ?int $maxPrecision = null): string
    {
        if (! is_finite($bytes)) {
            return sprintf('%s B', static::format($bytes, $precision, $maxPrecision));
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB'];

        $unitCount = count($units);

        for ($i = 0; (abs($bytes) / 1024) > 0.9 && ($i < $unitCount - 1); ++$i) {
            $bytes /= 1024;
        }

        return sprintf('%s %s', static::format($bytes, $precision, $maxPrecision), $units[$i]);
    }

    /**
     * Convert the number to its human-readable equivalent.
     */
    public static function abbreviate(float|int $number, int $precision = 0, ?int $maxPrecision = null): false|string
    {
        return static::forHumans($number, $precision, $maxPrecision, abbreviate: true);
    }

    /**
     * Convert the number to its human-readable equivalent.
     */
    public static function forHumans(float|int $number, int $precision = 0, ?int $maxPrecision = null, bool $abbreviate = false): false|string
    {
        return static::summarize($number, $precision, $maxPrecision, $abbreviate ? [
            3 => 'K',
            6 => 'M',
            9 => 'B',
            12 => 'T',
            15 => 'Q',
        ] : [
            3 => ' thousand',
            6 => ' million',
            9 => ' billion',
            12 => ' trillion',
            15 => ' quadrillion',
        ]);
    }

    /**
     * Convert the number to its human-readable equivalent.
     *
     * @param array<int, string> $units
     */
    protected static function summarize(float|int $number, int $precision = 0, ?int $maxPrecision = null, array $units = []): false|string
    {
        if (! is_finite($number)) {
            return static::format($number, $precision, $maxPrecision);
        }

        if (empty($units)) {
            $units = [
                3 => 'K',
                6 => 'M',
                9 => 'B',
                12 => 'T',
                15 => 'Q',
            ];
        }

        switch (true) {
            case (float) $number === 0.0:
                return static::format(0, $precision, $maxPrecision);
            case $number < 0:
                $summary = static::summarize(abs($number), $precision, $maxPrecision, $units);

                // Compare with zero at the same precision and locale so a magnitude
                // that rounds to zero does not retain its minus sign.
                return $summary === false || $summary === static::summarize(0, $precision, $maxPrecision, $units)
                    ? $summary
                    : '-' . $summary;
            case $number >= 1e15:
                $summary = static::summarize($number / 1e15, $precision, $maxPrecision, $units);

                return $summary === false ? false : $summary . end($units);
        }

        $numberExponent = (int) floor(log10($number));
        $displayExponent = max(0, $numberExponent - ($numberExponent % 3));
        $number /= 10 ** $displayExponent;

        $formatted = static::format($number, $precision, $maxPrecision);

        if ($formatted !== false && isset($units[$displayExponent + 3]) && static::parseFloat($formatted) >= 1000) {
            $number /= 1000;
            $displayExponent += 3;
            $formatted = static::format($number, $precision, $maxPrecision);
        }

        return $formatted === false ? false : trim($formatted . ($units[$displayExponent] ?? ''));
    }

    /**
     * Clamp the given number between the given minimum and maximum.
     */
    public static function clamp(float|int $number, float|int $min, float|int $max): float|int
    {
        return min(max($number, $min), $max);
    }

    /**
     * Split the given number into pairs of min/max values.
     *
     * @return list<array{float|int, float|int}>
     */
    public static function pairs(float|int $to, float|int $by, float|int $start = 0, float|int $offset = 1): array
    {
        if ($by === 0 || $by === 0.0) {
            throw new InvalidArgumentException('The $by argument must not be zero.');
        }

        $by = abs($by);

        $output = [];

        for ($lower = $start; $lower < $to; $lower += $by) {
            $upper = $lower + $by - $offset;

            if ($upper > $to) {
                $upper = $to;
            }

            $output[] = [$lower, $upper];
        }

        if ($output !== [] && $lower == $to && end($output)[1] < $to) {
            $output[] = [$lower, $to];
        }

        return $output;
    }

    /**
     * Remove any trailing zero digits after the decimal point of the given number.
     */
    public static function trim(float|int $number): float|int
    {
        if (is_int($number)) {
            return $number;
        }

        // A JSON round trip can round away digits according to serialize_precision.
        return self::tryConvertFloatToInteger($number) ?? $number;
    }

    /**
     * Execute the given callback using the given locale.
     *
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     * @return TReturn
     */
    public static function withLocale(string $locale, callable $callback): mixed
    {
        $hadPreviousLocale = CoroutineContext::has(self::LOCALE_CONTEXT_KEY);
        $previousLocale = CoroutineContext::get(self::LOCALE_CONTEXT_KEY);
        CoroutineContext::set(self::LOCALE_CONTEXT_KEY, $locale);

        try {
            return $callback();
        } finally {
            if ($hadPreviousLocale) {
                CoroutineContext::set(self::LOCALE_CONTEXT_KEY, $previousLocale);
            } else {
                CoroutineContext::forget(self::LOCALE_CONTEXT_KEY);
            }
        }
    }

    /**
     * Execute the given callback using the given currency.
     *
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     * @return TReturn
     */
    public static function withCurrency(string $currency, callable $callback): mixed
    {
        $hadPreviousCurrency = CoroutineContext::has(self::CURRENCY_CONTEXT_KEY);
        $previousCurrency = CoroutineContext::get(self::CURRENCY_CONTEXT_KEY);
        CoroutineContext::set(self::CURRENCY_CONTEXT_KEY, $currency);

        try {
            return $callback();
        } finally {
            if ($hadPreviousCurrency) {
                CoroutineContext::set(self::CURRENCY_CONTEXT_KEY, $previousCurrency);
            } else {
                CoroutineContext::forget(self::CURRENCY_CONTEXT_KEY);
            }
        }
    }

    /**
     * Set the default locale.
     */
    public static function useLocale(string $locale): void
    {
        if (static::applicationIsBooted()) {
            CoroutineContext::set(self::LOCALE_CONTEXT_KEY, $locale);

            return;
        }

        static::$locale = $locale;
    }

    /**
     * Set the default currency.
     */
    public static function useCurrency(string $currency): void
    {
        if (static::applicationIsBooted()) {
            CoroutineContext::set(self::CURRENCY_CONTEXT_KEY, $currency);

            return;
        }

        static::$currency = $currency;
    }

    /**
     * Get the default locale.
     */
    public static function defaultLocale(): string
    {
        return CoroutineContext::get(self::LOCALE_CONTEXT_KEY, static::$locale);
    }

    /**
     * Get the default currency.
     */
    public static function defaultCurrency(): string
    {
        return CoroutineContext::get(self::CURRENCY_CONTEXT_KEY, static::$currency);
    }

    /**
     * Determine if the application has finished booting.
     */
    protected static function applicationIsBooted(): bool
    {
        $container = Container::getInstance();

        return $container instanceof Application && $container->isBooted();
    }

    /**
     * Get the current coroutine's number formatter for the given configuration.
     *
     * Request locales have unbounded variations. Caching their formatters would grow worker memory indefinitely.
     */
    protected static function formatter(
        string $locale,
        int $style,
        ?int $precision = null,
        ?int $maxPrecision = null,
        bool $ordinal = false
    ): NumberFormatter {
        $key = self::FORMATTER_CONTEXT_KEY_PREFIX . $locale . '|' . $style . '|' . ($precision ?? '-') . '|' . ($maxPrecision ?? '-') . '|' . (int) $ordinal;

        return CoroutineContext::get($key)
            ?? static::rememberFormatter($key, static::newFormatter($locale, $style, $precision, $maxPrecision, $ordinal));
    }

    /**
     * Keep a number formatter for the rest of the current coroutine.
     */
    protected static function rememberFormatter(string $key, NumberFormatter $formatter): NumberFormatter
    {
        // Outside a coroutine, context values last as long as the process.
        return Coroutine::inCoroutine() ? CoroutineContext::set($key, $formatter) : $formatter;
    }

    /**
     * Create a new number formatter for the given configuration.
     */
    protected static function newFormatter(
        string $locale,
        int $style,
        ?int $precision = null,
        ?int $maxPrecision = null,
        bool $ordinal = false
    ): NumberFormatter {
        $formatter = new NumberFormatter($locale, $style);

        if (! is_null($maxPrecision)) {
            $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $maxPrecision);
        } elseif (! is_null($precision)) {
            $formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, $precision);
        }

        if ($ordinal) {
            $formatter->setTextAttribute(NumberFormatter::DEFAULT_RULESET, '%spellout-ordinal');
        }

        return $formatter;
    }

    /**
     * Ensure the "intl" PHP extension is installed.
     */
    protected static function ensureIntlExtensionIsInstalled(): void
    {
        if (! extension_loaded('intl')) {
            $method = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'];

            throw new RuntimeException('The "intl" PHP extension is required to use the [' . $method . '] method.');
        }
    }

    /**
     * Replace a negative number that would be formatted as zero with zero, avoiding a "-0" result.
     *
     * @param callable(float|int): (false|string) $format
     */
    protected static function withoutNegativeZero(float|int $number, callable $format): float|int
    {
        if ((float) $number === 0.0) {
            return 0;
        }

        return $number < 0 && $format(abs($number)) === $format(0) ? 0 : $number;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$locale = self::DEFAULT_LOCALE;
        static::$currency = self::DEFAULT_CURRENCY;
        static::flushMacros();
    }
}
