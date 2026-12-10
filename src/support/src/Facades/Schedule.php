<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Console\Scheduling\Schedule as ConsoleSchedule;

/**
 * @method static void alwaysOnOneServer(bool $value = true)
 * @method static \Hypervel\Console\Scheduling\CallbackEvent call(array{class-string|object, string}|callable|string $callback, array<array-key, mixed> $parameters = [])
 * @method static \Hypervel\Console\Scheduling\Event command(\Symfony\Component\Console\Command\Command|string $command, array<array-key, mixed> $parameters = [])
 * @method static string compileArrayInput(string|int $key, array<array-key, mixed> $value)
 * @method static \Hypervel\Support\Collection<int, \Hypervel\Console\Scheduling\Event> dueEvents(\Hypervel\Contracts\Foundation\Application $app)
 * @method static \Hypervel\Support\Collection<int, \Hypervel\Console\Scheduling\Event> dueEventsAt(\Hypervel\Contracts\Foundation\Application $app, \DateTimeInterface $time)
 * @method static array<int, \Hypervel\Console\Scheduling\Event> events()
 * @method static array<int, \Hypervel\Console\Scheduling\Event> eventsForEnvironments(array<int, string> $environments)
 * @method static \Hypervel\Console\Scheduling\Event exec(string $command, array<array-key, mixed> $parameters = [], bool $isSystem = true)
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static void group(\Closure $events)
 * @method static bool hasBeenInterruptedSince(\DateTimeInterface $time)
 * @method static bool hasMacro(string $name)
 * @method static \Hypervel\Console\Scheduling\CallbackEvent job(object|string $job, \UnitEnum|string|null $queue = null, \UnitEnum|string|null $connection = null)
 * @method static void macro(string $name, callable|object $macro)
 * @method static mixed macroCall(string $method, array<array-key, mixed> $parameters)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static bool serverShouldRun(\Hypervel\Console\Scheduling\Event $event, \DateTimeInterface $time)
 * @method static \Hypervel\Console\Scheduling\Schedule useCache(\UnitEnum|string|null $store)
 * @method static void whenTaskRunsLongerThan(\DateTimeInterface|\Carbon\CarbonInterval|int|float $threshold, (callable(\Hypervel\Console\Scheduling\Event, float): mixed) $handler)
 * @method static void withoutInterruptionPolling()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes at(string $time)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes between(string $startTime, string $endTime)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes cron(string $expression)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes daily()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes dailyAt(string $time)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes days(mixed $days)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes daysOfMonth(array<int>|int ...$days)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes description(string $description)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes environments(array<int, string|\UnitEnum>|string|\UnitEnum $environments)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes evenInMaintenanceMode()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes evenWhenPaused()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyFifteenMinutes()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyFifteenSeconds()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyFiveMinutes()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyFiveSeconds()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyFourHours(array<int, int|string>|int|string $offset = 0)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyFourMinutes()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyMinute()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyOddHour(array<int, int|string>|int|string $offset = 0)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everySecond()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everySixHours(array<int, int|string>|int|string $offset = 0)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyTenMinutes()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyTenSeconds()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyThirtyMinutes()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyThirtySeconds()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyThreeHours(array<int, int|string>|int|string $offset = 0)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyThreeMinutes()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyTwentySeconds()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyTwoHours(array<int, int|string>|int|string $offset = 0)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyTwoMinutes()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes everyTwoSeconds()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes fridays()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes hourly()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes hourlyAt(array<int, int|string>|int|string $offset)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes lastDayOfMonth(string $time = '0:0')
 * @method static void mergeAttributes(\Hypervel\Console\Scheduling\Event $event)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes mondays()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes monthly()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes monthlyOn(int $dayOfMonth = 1, string $time = '0:0')
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes name(string $description)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes onOneServer()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes quarterly()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes quarterlyOn(int $dayOfQuarter = 1, string $time = '0:0')
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes runInBackground()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes saturdays()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes skip(callable|bool $callback)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes sundays()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes thursdays()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes timezone(\DateTimeZone|\UnitEnum|string $timezone)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes tuesdays()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes twiceDaily(int $first = 1, int $second = 13)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes twiceDailyAt(int $first = 1, int $second = 13, int $offset = 0)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes twiceMonthly(int $first = 1, int $second = 16, string $time = '0:0')
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes unlessBetween(string $startTime, string $endTime)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes wednesdays()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes weekdays()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes weekends()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes weekly()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes weeklyOn(mixed $dayOfWeek, string $time = '0:0')
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes when(callable|bool $callback)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes withAttributes(array<array-key, mixed> $attributes)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes withoutOverlapping(int $expiresAt = 1440, bool $releaseOnTerminationSignals = true)
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes yearly()
 * @method static \Hypervel\Console\Scheduling\PendingEventAttributes yearlyOn(int $month = 1, string|int $dayOfMonth = 1, string $time = '0:0')
 *
 * @see \Hypervel\Console\Scheduling\Schedule
 */
class Schedule extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return ConsoleSchedule::class;
    }
}
