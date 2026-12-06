<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

use function abs;
use function is_string;
use function preg_last_error_msg;
use function preg_match;
use function rtrim;
use function sprintf;
use function str_pad;
use function strlen;

/**
 * Preserve exact timestamp fractions while using native calendar and zone conversion.
 *
 * @internal
 */
class TimestampParser
{
    private const string PATTERN = '~\A
        (?<year>[0-9]{4})-(?<month>[0-9]{1,2})-(?<day>[0-9]{1,2})
        (?:(?:[Tt]|[\x20\t]+)
            (?<hour>[0-9]{1,2}):(?<minute>[0-9]{2}):(?<second>[0-9]{2})
            (?:\.(?<fraction>[0-9]*+))?
            (?:[\x20\t]*(?:Z|(?<sign>[-+])(?<offsetHour>[0-9]{1,2})
                (?::(?<offsetMinute>[0-9]{2}))?))?
        )?\z~x';

    /**
     * Match timestamp syntax without accepting native date rollover as validation.
     */
    public static function matches(string $value): bool
    {
        return self::match($value) !== null;
    }

    /**
     * Resolve a timestamp without discarding fractional precision.
     */
    public static function parse(string $value): DateTimeImmutable|string
    {
        [$date, $fraction] = self::resolve($value);

        return strlen($fraction) <= 6 ? $date : self::render($date, $fraction);
    }

    /**
     * Format either timestamp payload without changing its represented instant.
     */
    public static function format(DateTimeImmutable|string $value): string
    {
        [$date, $fraction] = is_string($value)
            ? self::resolve($value)
            : [$value, rtrim($value->format('u'), '0')];

        return self::render($date, $fraction);
    }

    /**
     * Compare timestamps by whole seconds and exact fractional digits, not their offsets.
     */
    public static function canonicalKey(DateTimeImmutable|string $value): string
    {
        [$date, $fraction] = is_string($value)
            ? self::resolve($value)
            : [$value, rtrim($value->format('u'), '0')];

        return $date->format('U') . ':' . $fraction;
    }

    /**
     * Match the shared date and date-time grammar before resolving fields.
     *
     * @return null|array<int|string, null|string>
     */
    private static function match(string $value): ?array
    {
        $matched = preg_match(self::PATTERN, $value, $matches, PREG_UNMATCHED_AS_NULL);

        if ($matched === false) {
            throw new RuntimeException(preg_last_error_msg());
        }

        if ($matched === 0) {
            return null;
        }

        if ($matches['hour'] === null && (strlen($matches['month']) !== 2 || strlen($matches['day']) !== 2)) {
            return null;
        }

        return $matches;
    }

    /**
     * Validate all fields before constructing a date with an explicit offset.
     *
     * @return array{DateTimeImmutable, string}
     */
    private static function resolve(string $value): array
    {
        $fields = self::match($value);

        if ($fields === null) {
            throw new InvalidArgumentException('The YAML timestamp has invalid syntax.');
        }

        $year = (int) $fields['year'];
        $month = (int) $fields['month'];
        $day = (int) $fields['day'];
        $hour = (int) $fields['hour'];
        $minute = (int) $fields['minute'];
        $second = (int) $fields['second'];
        $offsetHour = (int) $fields['offsetHour'];
        $offsetMinute = (int) $fields['offsetMinute'];
        $days = match ($month) {
            2 => $year % 4 === 0 && ($year % 100 !== 0 || $year % 400 === 0) ? 29 : 28,
            4, 6, 9, 11 => 30,
            default => 31,
        };

        // Native date and zone constructors normalize invalid fields, including leap days.
        if ($month < 1 || $month > 12 || $day < 1 || $day > $days
            || $hour > 23 || $minute > 59 || $second > 59
            || $offsetHour > 23 || $offsetMinute > 59) {
            throw new InvalidArgumentException('The YAML timestamp contains an invalid date, time, or offset.');
        }

        $fraction = rtrim($fields['fraction'] ?? '', '0');
        $microseconds = strlen($fraction) <= 6 ? str_pad($fraction, 6, '0') : '000000';
        $zone = new DateTimeZone(sprintf('%s%02d:%02d', $fields['sign'] ?? '+', $offsetHour, $offsetMinute));
        $date = new DateTimeImmutable(sprintf(
            '%04d-%02d-%02d %02d:%02d:%02d.%s',
            $year,
            $month,
            $day,
            $hour,
            $minute,
            $second,
            $microseconds,
        ), $zone);

        return [$date, $fraction];
    }

    /**
     * Preserve representable offsets and shorten exact UTC midnight to a date.
     */
    private static function render(DateTimeImmutable $date, string $fraction): string
    {
        $offset = $date->getOffset();

        if ($offset % 60 !== 0) {
            $date = $date->setTimezone(new DateTimeZone('UTC'));
            $offset = 0;
        }

        $year = (int) $date->format('Y');

        if ($year < 0 || $year > 9999 || abs($offset) >= 86400) {
            throw new InvalidArgumentException('The date cannot be represented by the YAML timestamp grammar.');
        }

        if ($offset === 0 && $fraction === '' && $date->format('His') === '000000') {
            return $date->format('Y-m-d');
        }

        return $date->format('Y-m-d\TH:i:s')
            . ($fraction === '' ? '' : '.' . $fraction)
            . ($offset === 0 ? 'Z' : $date->format('P'));
    }
}
