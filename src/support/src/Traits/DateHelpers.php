<?php

declare(strict_types=1);

namespace Hypervel\Support\Traits;

use Carbon\OverflowMode;
use InvalidArgumentException;
use Symfony\Component\Uid\TimeBasedUidInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

trait DateHelpers
{
    use Conditionable;
    use Dumpable;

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

        return $date->add("
            {$weeks} weeks {$days} days
            {$hours} hours {$minutes} minutes {$seconds} seconds {$microseconds} microseconds
        ");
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

        return $date->sub("
            {$weeks} weeks {$days} days
            {$hours} hours {$minutes} minutes {$seconds} seconds {$microseconds} microseconds
        ");
    }
}
