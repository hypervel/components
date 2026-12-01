<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Support;

use DateTimeImmutable;
use DateTimeZone;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Json;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Exceptions\HydrationException;
use JsonException;
use ValueError;
use stdClass;

class Wire
{
    /**
     * Require a wire boolean at the given pointer.
     */
    public static function boolean(mixed $value, string $pointer): bool
    {
        if (! is_bool($value)) {
            throw new HydrationException('Expected boolean at [' . $pointer . '].');
        }

        return $value;
    }

    /**
     * Read a wire date without application date factories.
     */
    public static function date(mixed $value, string $pointer): CarbonImmutable
    {
        if (! is_string($value)) {
            throw new HydrationException('Expected date string at [' . $pointer . '].');
        }

        try {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        } catch (ValueError $exception) {
            throw new HydrationException('Invalid date at [' . $pointer . '].', previous: $exception);
        }

        $errors = DateTimeImmutable::getLastErrors();

        if ($date === false || ($errors !== false && ($errors['warning_count'] !== 0 || $errors['error_count'] !== 0))) {
            throw new HydrationException('Invalid date at [' . $pointer . '].');
        }

        return CarbonImmutable::instance($date);
    }

    /**
     * Read a wire date-time without application date factories.
     */
    public static function dateTime(mixed $value, string $pointer): CarbonImmutable
    {
        if (! is_string($value)) {
            throw new HydrationException('Expected date-time string at [' . $pointer . '].');
        }

        // RFC 3339 permits finer fractions than PHP's microsecond precision.
        /** @var string $value */
        $value = preg_replace('/(\.[0-9]{6})[0-9]+/', '$1', $value);

        try {
            $date = DateTimeImmutable::createFromFormat(str_contains($value, '.') ? '!Y-m-d\TH:i:s.uP' : '!Y-m-d\TH:i:sP', str_replace(['t', 'z'], ['T', 'Z'], $value), new DateTimeZone('UTC'));
        } catch (ValueError $exception) {
            throw new HydrationException('Invalid date-time at [' . $pointer . '].', previous: $exception);
        }

        $errors = DateTimeImmutable::getLastErrors();

        if ($date === false || ($errors !== false && ($errors['warning_count'] !== 0 || $errors['error_count'] !== 0))) {
            throw new HydrationException('Invalid date-time at [' . $pointer . '].');
        }

        return CarbonImmutable::instance($date);
    }

    /**
     * Decode JSON without changing object and list kinds.
     */
    public static function decode(string $json, string $pointer, bool $bigIntegersAsStrings = false): mixed
    {
        try {
            return Json::decode($json, assoc: false, flags: $bigIntegersAsStrings ? JSON_BIGINT_AS_STRING : 0);
        } catch (JsonException $exception) {
            throw new HydrationException('Invalid JSON at [' . $pointer . '].', previous: $exception);
        }
    }

    /**
     * Require a wire integer at the given pointer.
     */
    public static function integer(mixed $value, string $pointer): int
    {
        if (! (is_int($value) || (is_float($value) && is_finite($value) && abs($value) <= 9_007_199_254_740_991 && floor($value) === $value))) {
            throw new HydrationException('Expected integer at [' . $pointer . '].');
        }

        return (int) $value;
    }

    /**
     * Require a wire list at the given pointer.
     *
     * @return list<mixed>
     */
    public static function list(mixed $value, string $pointer): array
    {
        if (! (is_array($value) && array_is_list($value))) {
            throw new HydrationException('Expected list at [' . $pointer . '].');
        }

        return $value;
    }

    /**
     * Require a wire finite number at the given pointer.
     */
    public static function number(mixed $value, string $pointer): float
    {
        if (! (is_int($value) || (is_float($value) && is_finite($value)))) {
            throw new HydrationException('Expected finite number at [' . $pointer . '].');
        }

        return (float) $value;
    }

    /**
     * Require a wire object at the given pointer.
     */
    public static function object(mixed $value, string $pointer): stdClass
    {
        if (! $value instanceof stdClass) {
            throw new HydrationException('Expected object at [' . $pointer . '].');
        }

        return $value;
    }

    /**
     * Require a wire finite scalar at the given pointer.
     */
    public static function scalar(mixed $value, string $pointer): bool|float|int|string|null
    {
        if (! ($value === null || is_string($value) || is_int($value) || is_bool($value) || (is_float($value) && is_finite($value)))) {
            throw new HydrationException('Expected finite scalar at [' . $pointer . '].');
        }

        return $value;
    }

    /**
     * Require a wire string at the given pointer.
     */
    public static function string(mixed $value, string $pointer): string
    {
        if (! is_string($value)) {
            throw new HydrationException('Expected string at [' . $pointer . '].');
        }

        return $value;
    }

    /**
     * Require a wire discriminator tag at the given pointer.
     */
    public static function tag(mixed $value, string $pointer): string
    {
        if (! (is_string($value) || is_int($value) || is_bool($value) || (is_float($value) && is_finite($value)))) {
            throw new HydrationException('Expected discriminator tag at [' . $pointer . '].');
        }

        return is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
    }
}
