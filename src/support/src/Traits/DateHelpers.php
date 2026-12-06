<?php

declare(strict_types=1);

namespace Hypervel\Support\Traits;

use Carbon\OverflowMode;
use DateTimeImmutable;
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
use function str_contains;

trait DateHelpers
{
    use Conditionable;
    use Dumpable;

    /**
     * Create a date from a specific format.
     *
     * @TODO: Once our minimum Carbon version includes https://github.com/CarbonPHP/carbon/pull/179,
     * compare SQL timestamp parsing again and remove this override if it no longer saves time.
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
     * Format the date as an ISO 8601 timestamp with microseconds.
     *
     * @TODO: Remove this override once our minimum Carbon version includes
     * https://github.com/CarbonPHP/carbon/pull/177 and preserves custom ISO tokens on subclasses.
     */
    public function toISOString(bool $keepOffset = false): ?string
    {
        // Carbon uses a fixed UTC format for ordinary JSON dates. Subclasses may customize its ISO tokens.
        if (static::class === self::class && ! $keepOffset) {
            $year = (int) $this->rawFormat('Y');

            if ($year >= 1 && $year <= 9999) {
                $date = $this->getOffset() === 0 ? $this : $this->avoidMutation()->utc();

                return $date->rawFormat('Y-m-d\TH:i:s.u\Z');
            }
        }

        return parent::toISOString($keepOffset);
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

        return static::createFromInterface($id->getDateTime());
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
