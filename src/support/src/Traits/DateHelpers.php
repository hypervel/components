<?php

declare(strict_types=1);

namespace Hypervel\Support\Traits;

use Carbon\OverflowMode;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use Symfony\Component\Uid\TimeBasedUidInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

use function abs;
use function compact;
use function implode;
use function is_float;
use function is_string;
use function number_format;
use function spl_object_id;
use function str_contains;

trait DateHelpers
{
    use Conditionable;
    use Dumpable;

    /**
     * Preserve Carbon's property setters when converting a native date.
     *
     * @TODO: Remove once our minimum Carbon initializes the object ID in instance().
     * Native conversion skips it for mutable dates and, since 3.16.1, immutable dates.
     */
    public static function instance(DateTimeInterface $date): static
    {
        $instance = parent::instance($date);
        $instance->constructedObjectId ??= spl_object_id($instance);

        return $instance;
    }

    /**
     * Create a date from a specific format.
     */
    public static function rawCreateFromFormat(string $format, string $time, mixed $timezone = null): ?static
    {
        // SQL timestamps need none of Carbon's format rewrites. Test clocks can change the input timezone.
        if (static::class === self::class && $timezone === null
            && ($format === 'Y-m-d H:i:s' || $format === 'Y-m-d H:i:s.u')
            && ! static::hasTestNow()) {
            $date = DateTimeImmutable::createFromFormat($format, $time);

            if ($date !== false) {
                static::$lastErrors = DateTimeImmutable::getLastErrors();

                // Carbon's clone hook initializes the object identity of dates created by PHP.
                return clone static::createFromInterface($date);
            }
        }

        return parent::rawCreateFromFormat($format, $time, $timezone);
    }

    /**
     * Create a date instance from a given time-based UUID or ULID.
     */
    public static function createFromId(Uuid|Ulid|string $id): static
    {
        if (is_string($id)) {
            $id = Ulid::isValid($id) ? Ulid::fromString($id) : Uuid::fromString($id);
        }

        if (! $id instanceof TimeBasedUidInterface) {
            throw new InvalidArgumentException(
                'The given UUID is not time-based and cannot be converted to a date.'
            );
        }

        return static::instance($id->getDateTime());
    }

    /**
     * Get the date / time plus a given amount of time.
     */
    public function plus(
        int $years = 0,
        int $months = 0,
        int|float $weeks = 0,
        int|float $days = 0,
        int|float $hours = 0,
        int|float $minutes = 0,
        int|float $seconds = 0,
        int|float $microseconds = 0,
        OverflowMode|bool|null $overflow = null,
        ?int $anchorDay = null,
    ): static {
        $date = $this;

        // Keep Laravel's real methods with Carbon's full signature. Skip zero calendar units to avoid
        // copying an immutable date, unless an anchor needs Carbon's overflow validation.
        if ($years !== 0 || $anchorDay !== null) {
            $date = $date->add('years', $years, $overflow, $anchorDay);
        }

        if ($months !== 0) {
            $date = $date->add('months', $months, $overflow, $anchorDay);
        }

        return $date->add(self::formatInterval(compact('weeks', 'days', 'hours', 'minutes', 'seconds', 'microseconds')));
    }

    /**
     * Get the date / time minus a given amount of time.
     */
    public function minus(
        int $years = 0,
        int $months = 0,
        int|float $weeks = 0,
        int|float $days = 0,
        int|float $hours = 0,
        int|float $minutes = 0,
        int|float $seconds = 0,
        int|float $microseconds = 0,
        OverflowMode|bool|null $overflow = null,
        ?int $anchorDay = null,
    ): static {
        $date = $this;

        if ($years !== 0 || $anchorDay !== null) {
            $date = $date->sub('years', $years, $overflow, $anchorDay);
        }

        if ($months !== 0) {
            $date = $date->sub('months', $months, $overflow, $anchorDay);
        }

        return $date->sub(self::formatInterval(compact('weeks', 'days', 'hours', 'minutes', 'seconds', 'microseconds')));
    }

    /**
     * Format numeric units for Carbon's decimal-only interval parser.
     *
     * @param array<string, float|int> $units
     */
    private static function formatInterval(array $units): string
    {
        $parts = [];

        foreach ($units as $unit => $value) {
            $number = (string) $value;

            if (is_float($value) && str_contains($number, 'E')) {
                $number = number_format($value, abs($value) < 1 ? 14 : 0, '.', '');
            }

            $parts[] = "{$number} {$unit}";
        }

        return implode(' ', $parts);
    }
}
