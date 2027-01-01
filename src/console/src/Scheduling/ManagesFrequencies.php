<?php

declare(strict_types=1);

namespace Hypervel\Console\Scheduling;

use Closure;
use Cron\CronExpression;
use DateInvalidTimeZoneException;
use DateTimeZone;
use Hypervel\Support\Arr;
use Hypervel\Support\CarbonImmutable;
use InvalidArgumentException;
use UnitEnum;

use function explode;
use function func_get_args;
use function Hypervel\Support\enum_value;
use function implode;
use function is_array;
use function is_string;
use function preg_match;
use function preg_split;

trait ManagesFrequencies
{
    /**
     * The Cron expression representing the event's frequency.
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function cron(string $expression): static
    {
        // Parsing here reports a bad expression when it is registered, not when the scheduler next runs.
        // Later frequency methods replace fields by position, so keep the five parsed fields.
        $expression = (string) new CronExpression($expression);

        $this->validateCronRangesAndSteps($expression);

        $this->expression = $expression;

        return $this;
    }

    /**
     * Reject month and weekday ranges and steps that dragonmantank/cron-expression runs on the wrong days.
     *
     * @TODO Remove once Hypervel\Support\Cron replaces the library, or once a release includes its
     * pull request 226 and rejects a single name with a step, such as "MON/2".
     *
     * @throws InvalidArgumentException
     */
    private function validateCronRangesAndSteps(string $expression): void
    {
        $fields = explode(' ', $expression);

        foreach ([3, 4] as $position) {
            foreach (explode(',', $fields[$position]) as $item) {
                if (preg_match('/[a-z]/i', $item) === 1 && preg_match('/[-\/]/', $item) === 1) {
                    throw new InvalidArgumentException(
                        "The cron item [{$item}] uses a name in a range or step. Write month and weekday ranges and steps with numbers, such as [1-5] for Monday to Friday."
                    );
                }

                if ($position === 4
                    && preg_match('/^(\d+)-(\d+)\/\d+$/', $item, $bounds) === 1
                    && ((int) $bounds[1] >= (int) $bounds[2] || ((int) $bounds[1] === 0 && (int) $bounds[2] === 7))
                ) {
                    throw new InvalidArgumentException(
                        "The cron weekday item [{$item}] steps over a range that does not increase within one week. Write it as increasing days from 0 to 6 or 1 to 7, such as [5-7/2]."
                    );
                }
            }
        }
    }

    /**
     * Schedule the event to run between two 24-hour clock times.
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function between(string $startTime, string $endTime): static
    {
        return $this->when($this->inTimeInterval($startTime, $endTime));
    }

    /**
     * Schedule the event to not run between two 24-hour clock times.
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function unlessBetween(string $startTime, string $endTime): static
    {
        return $this->skip($this->inTimeInterval($startTime, $endTime));
    }

    /**
     * Get a filter that checks the current time against a daily window in the event's timezone.
     *
     * @throws InvalidArgumentException
     */
    private function inTimeInterval(string $startTime, string $endTime): Closure
    {
        $start = $this->parseClockTime($startTime);
        $end = $this->parseClockTime($endTime);

        // The window may be declared on a group and copied to its tasks, so read the timezone of the task being checked.
        return static function (Event $event) use ($start, $end): bool {
            $now = CarbonImmutable::now($event->timezone);
            $startTime = $now->setTime(...$start);
            $endTime = $now->setTime(...$end);

            if ($endTime->lessThan($startTime)) {
                if ($startTime->greaterThan($now)) {
                    $startTime = $startTime->subDay();
                } else {
                    $endTime = $endTime->addDay();
                }
            }

            return $now->between($startTime, $endTime);
        };
    }

    /**
     * Schedule the event to run every second.
     *
     * @return $this
     */
    public function everySecond(): static
    {
        return $this->repeatEvery(1);
    }

    /**
     * Schedule the event to run every two seconds.
     *
     * @return $this
     */
    public function everyTwoSeconds(): static
    {
        return $this->repeatEvery(2);
    }

    /**
     * Schedule the event to run every five seconds.
     *
     * @return $this
     */
    public function everyFiveSeconds(): static
    {
        return $this->repeatEvery(5);
    }

    /**
     * Schedule the event to run every ten seconds.
     *
     * @return $this
     */
    public function everyTenSeconds(): static
    {
        return $this->repeatEvery(10);
    }

    /**
     * Schedule the event to run every fifteen seconds.
     *
     * @return $this
     */
    public function everyFifteenSeconds(): static
    {
        return $this->repeatEvery(15);
    }

    /**
     * Schedule the event to run every twenty seconds.
     *
     * @return $this
     */
    public function everyTwentySeconds(): static
    {
        return $this->repeatEvery(20);
    }

    /**
     * Schedule the event to run every thirty seconds.
     *
     * @return $this
     */
    public function everyThirtySeconds(): static
    {
        return $this->repeatEvery(30);
    }

    /**
     * Schedule the event to run multiple times per minute.
     *
     * @param int<1, 59> $seconds
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    protected function repeatEvery(int $seconds): static
    {
        if ($seconds <= 0) {
            throw new InvalidArgumentException("The seconds [{$seconds}] must be greater than zero.");
        }

        if (60 % $seconds !== 0) {
            throw new InvalidArgumentException("The seconds [{$seconds}] are not evenly divisible by 60.");
        }

        $this->repeatSeconds = $seconds;

        return $this->everyMinute();
    }

    /**
     * Schedule the event to run every minute.
     *
     * @return $this
     */
    public function everyMinute(): static
    {
        return $this->spliceIntoPosition(1, '*');
    }

    /**
     * Schedule the event to run every two minutes.
     *
     * @return $this
     */
    public function everyTwoMinutes(): static
    {
        return $this->spliceIntoPosition(1, '*/2');
    }

    /**
     * Schedule the event to run every three minutes.
     *
     * @return $this
     */
    public function everyThreeMinutes(): static
    {
        return $this->spliceIntoPosition(1, '*/3');
    }

    /**
     * Schedule the event to run every four minutes.
     *
     * @return $this
     */
    public function everyFourMinutes(): static
    {
        return $this->spliceIntoPosition(1, '*/4');
    }

    /**
     * Schedule the event to run every five minutes.
     *
     * @return $this
     */
    public function everyFiveMinutes(): static
    {
        return $this->spliceIntoPosition(1, '*/5');
    }

    /**
     * Schedule the event to run every ten minutes.
     *
     * @return $this
     */
    public function everyTenMinutes(): static
    {
        return $this->spliceIntoPosition(1, '*/10');
    }

    /**
     * Schedule the event to run every fifteen minutes.
     *
     * @return $this
     */
    public function everyFifteenMinutes(): static
    {
        return $this->spliceIntoPosition(1, '*/15');
    }

    /**
     * Schedule the event to run every thirty minutes.
     *
     * @return $this
     */
    public function everyThirtyMinutes(): static
    {
        return $this->spliceIntoPosition(1, '*/30');
    }

    /**
     * Schedule the event to run hourly.
     *
     * @return $this
     */
    public function hourly(): static
    {
        return $this->spliceIntoPosition(1, 0);
    }

    /**
     * Schedule the event to run hourly at a given offset in the hour.
     *
     * @param array<int, int<0, 59>|string>|int<0, 59>|string $offset
     * @return $this
     */
    public function hourlyAt(array|int|string $offset): static
    {
        return $this->hourBasedSchedule($offset, '*');
    }

    /**
     * Schedule the event to run every odd hour.
     *
     * @param array<int, int|string>|int|string $offset
     * @return $this
     */
    public function everyOddHour(array|int|string $offset = 0): static
    {
        return $this->hourBasedSchedule($offset, '1-23/2');
    }

    /**
     * Schedule the event to run every two hours.
     *
     * @param array<int, int|string>|int|string $offset
     * @return $this
     */
    public function everyTwoHours(array|int|string $offset = 0): static
    {
        return $this->hourBasedSchedule($offset, '*/2');
    }

    /**
     * Schedule the event to run every three hours.
     *
     * @param array<int, int|string>|int|string $offset
     * @return $this
     */
    public function everyThreeHours(array|int|string $offset = 0): static
    {
        return $this->hourBasedSchedule($offset, '*/3');
    }

    /**
     * Schedule the event to run every four hours.
     *
     * @param array<int, int|string>|int|string $offset
     * @return $this
     */
    public function everyFourHours(array|int|string $offset = 0): static
    {
        return $this->hourBasedSchedule($offset, '*/4');
    }

    /**
     * Schedule the event to run every six hours.
     *
     * @param array<int, int|string>|int|string $offset
     * @return $this
     */
    public function everySixHours(array|int|string $offset = 0): static
    {
        return $this->hourBasedSchedule($offset, '*/6');
    }

    /**
     * Schedule the event to run daily.
     *
     * @return $this
     */
    public function daily(): static
    {
        return $this->hourBasedSchedule(0, 0);
    }

    /**
     * Schedule the command at a given time.
     *
     * @return $this
     */
    public function at(string $time): static
    {
        return $this->dailyAt($time);
    }

    /**
     * Schedule the event to run daily at a given 24-hour clock time (10:00, 19:30, etc).
     *
     * Tasks start on the minute, so seconds in the time are ignored.
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function dailyAt(string $time): static
    {
        [$hour, $minute] = $this->parseClockTime($time);

        return $this->hourBasedSchedule($minute, $hour);
    }

    /**
     * Schedule the event to run twice daily.
     *
     * @param int<0, 23> $first
     * @param int<0, 23> $second
     * @return $this
     */
    public function twiceDaily(int $first = 1, int $second = 13): static
    {
        return $this->twiceDailyAt($first, $second, 0);
    }

    /**
     * Schedule the event to run twice daily at a given offset.
     *
     * @param int<0, 23> $first
     * @param int<0, 23> $second
     * @param int<0, 59> $offset
     * @return $this
     */
    public function twiceDailyAt(int $first = 1, int $second = 13, int $offset = 0): static
    {
        $hours = $first . ',' . $second;

        return $this->hourBasedSchedule($offset, $hours);
    }

    /**
     * Schedule the event to run at the given minutes and hours.
     *
     * @param array<int, int|string>|int|string $minutes
     * @param array<int, int|string>|int|string $hours
     * @return $this
     */
    protected function hourBasedSchedule(array|int|string $minutes, array|int|string $hours): static
    {
        $minutes = is_array($minutes) ? implode(',', $minutes) : $minutes;

        $hours = is_array($hours) ? implode(',', $hours) : $hours;

        return $this->spliceIntoPosition(1, $minutes)
            ->spliceIntoPosition(2, $hours);
    }

    /**
     * Schedule the event to run only on weekdays.
     *
     * @return $this
     */
    public function weekdays(): static
    {
        return $this->days(Schedule::MONDAY . '-' . Schedule::FRIDAY);
    }

    /**
     * Schedule the event to run only on weekends.
     *
     * @return $this
     */
    public function weekends(): static
    {
        return $this->days(Schedule::SATURDAY . ',' . Schedule::SUNDAY);
    }

    /**
     * Schedule the event to run only on Mondays.
     *
     * @return $this
     */
    public function mondays(): static
    {
        return $this->days(Schedule::MONDAY);
    }

    /**
     * Schedule the event to run only on Tuesdays.
     *
     * @return $this
     */
    public function tuesdays(): static
    {
        return $this->days(Schedule::TUESDAY);
    }

    /**
     * Schedule the event to run only on Wednesdays.
     *
     * @return $this
     */
    public function wednesdays(): static
    {
        return $this->days(Schedule::WEDNESDAY);
    }

    /**
     * Schedule the event to run only on Thursdays.
     *
     * @return $this
     */
    public function thursdays(): static
    {
        return $this->days(Schedule::THURSDAY);
    }

    /**
     * Schedule the event to run only on Fridays.
     *
     * @return $this
     */
    public function fridays(): static
    {
        return $this->days(Schedule::FRIDAY);
    }

    /**
     * Schedule the event to run only on Saturdays.
     *
     * @return $this
     */
    public function saturdays(): static
    {
        return $this->days(Schedule::SATURDAY);
    }

    /**
     * Schedule the event to run only on Sundays.
     *
     * @return $this
     */
    public function sundays(): static
    {
        return $this->days(Schedule::SUNDAY);
    }

    /**
     * Schedule the event to run weekly.
     *
     * @return $this
     */
    public function weekly(): static
    {
        return $this->spliceIntoPosition(1, 0)
            ->spliceIntoPosition(2, 0)
            ->spliceIntoPosition(5, 0);
    }

    /**
     * Schedule the event to run weekly on a given day and time.
     *
     * @return $this
     */
    public function weeklyOn(mixed $dayOfWeek, string $time = '0:0'): static
    {
        $this->dailyAt($time);

        return $this->days($dayOfWeek);
    }

    /**
     * Schedule the event to run monthly.
     *
     * @return $this
     */
    public function monthly(): static
    {
        return $this->spliceIntoPosition(1, 0)
            ->spliceIntoPosition(2, 0)
            ->spliceIntoPosition(3, 1);
    }

    /**
     * Schedule the event to run monthly on a given day and time.
     *
     * @param int<1, 31> $dayOfMonth
     * @return $this
     */
    public function monthlyOn(int $dayOfMonth = 1, string $time = '0:0'): static
    {
        $this->dailyAt($time);

        return $this->spliceIntoPosition(3, $dayOfMonth);
    }

    /**
     * Schedule the event to run twice monthly at a given time.
     *
     * @param int<1, 31> $first
     * @param int<1, 31> $second
     * @return $this
     */
    public function twiceMonthly(int $first = 1, int $second = 16, string $time = '0:0'): static
    {
        $daysOfMonth = $first . ',' . $second;

        $this->dailyAt($time);

        return $this->spliceIntoPosition(3, $daysOfMonth);
    }

    /**
     * Schedule the event to run on the last day of the month.
     *
     * @return $this
     */
    public function lastDayOfMonth(string $time = '0:0'): static
    {
        $this->dailyAt($time);

        return $this->spliceIntoPosition(3, 'L');
    }

    /**
     * Schedule the event to run on specific days of the month.
     *
     * @param array<int<1, 31>>|int<1, 31> ...$days
     * @return $this
     */
    public function daysOfMonth(int|array ...$days): static
    {
        $this->dailyAt('0:0');

        return $this->spliceIntoPosition(3, implode(',', Arr::flatten($days, 1)));
    }

    /**
     * Schedule the event to run quarterly.
     *
     * @return $this
     */
    public function quarterly(): static
    {
        return $this->spliceIntoPosition(1, 0)
            ->spliceIntoPosition(2, 0)
            ->spliceIntoPosition(3, 1)
            ->spliceIntoPosition(4, '1-12/3');
    }

    /**
     * Schedule the event to run quarterly on a given day and time.
     *
     * @return $this
     */
    public function quarterlyOn(int $dayOfQuarter = 1, string $time = '0:0'): static
    {
        $this->dailyAt($time);

        return $this->spliceIntoPosition(3, $dayOfQuarter)
            ->spliceIntoPosition(4, '1-12/3');
    }

    /**
     * Schedule the event to run yearly.
     *
     * @return $this
     */
    public function yearly(): static
    {
        return $this->spliceIntoPosition(1, 0)
            ->spliceIntoPosition(2, 0)
            ->spliceIntoPosition(3, 1)
            ->spliceIntoPosition(4, 1);
    }

    /**
     * Schedule the event to run yearly on a given month, day, and time.
     *
     * @return $this
     */
    public function yearlyOn(int $month = 1, int|string $dayOfMonth = 1, string $time = '0:0'): static
    {
        $this->dailyAt($time);

        return $this->spliceIntoPosition(3, $dayOfMonth)
            ->spliceIntoPosition(4, $month);
    }

    /**
     * Set the days of the week the command should run on.
     *
     * @return $this
     */
    public function days(mixed $days): static
    {
        $days = is_array($days) ? $days : func_get_args();

        return $this->spliceIntoPosition(5, implode(',', $days));
    }

    /**
     * Set the timezone the date should be evaluated on.
     *
     * @return $this
     *
     * @throws DateInvalidTimeZoneException
     */
    public function timezone(DateTimeZone|UnitEnum|string $timezone): static
    {
        $timezone = $timezone instanceof UnitEnum ? (string) enum_value($timezone) : $timezone;

        if (is_string($timezone)) {
            // Building the zone reports a bad name when it is set, not when the scheduler next runs.
            new DateTimeZone($timezone);
        }

        $this->timezone = $timezone;

        return $this;
    }

    /**
     * Splice the given value into the given position of the expression.
     *
     * @return $this
     */
    protected function spliceIntoPosition(int $position, int|string $value): static
    {
        $segments = preg_split('/\s+/', $this->expression);

        // @phpstan-ignore offsetAccess.nonOffsetAccessible (the fixed pattern always splits)
        $segments[$position - 1] = (string) $value;

        return $this->cron(implode(' ', $segments));
    }

    /**
     * Parse a 24-hour clock time such as 9, 9:30 or 21:05:00.
     *
     * @return array{int, int, int} the hour, minute and second
     *
     * @throws InvalidArgumentException
     */
    private function parseClockTime(string $time): array
    {
        if (preg_match('/^(\d{1,2})(?::(\d{1,2}))?(?::(\d{1,2}))?$/D', $time, $matches) === 1) {
            $hour = (int) $matches[1];
            $minute = (int) ($matches[2] ?? 0);
            $second = (int) ($matches[3] ?? 0);

            if ($hour <= 23 && $minute <= 59 && $second <= 59) {
                return [$hour, $minute, $second];
            }
        }

        throw new InvalidArgumentException("The time [{$time}] must be a 24-hour clock time such as 9:30 or 21:05:00.");
    }
}
