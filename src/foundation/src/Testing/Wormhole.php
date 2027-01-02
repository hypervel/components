<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Hypervel\Support\Carbon;
use Hypervel\Support\Facades\Date;

class Wormhole
{
    /**
     * Create a new wormhole instance.
     *
     * @param int $value the amount of time to travel
     */
    public function __construct(
        public int $value,
    ) {
    }

    /**
     * Travel forward the given number of microseconds.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function microsecond(?Closure $callback = null): mixed
    {
        return $this->microseconds($callback);
    }

    /**
     * Travel forward the given number of microseconds.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function microseconds(?Closure $callback = null): mixed
    {
        return $this->travelTo(Date::now()->addMicroseconds($this->value), $callback);
    }

    /**
     * Travel forward the given number of milliseconds.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function millisecond(?Closure $callback = null): mixed
    {
        return $this->milliseconds($callback);
    }

    /**
     * Travel forward the given number of milliseconds.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function milliseconds(?Closure $callback = null): mixed
    {
        return $this->travelTo(Date::now()->addMilliseconds($this->value), $callback);
    }

    /**
     * Travel forward the given number of seconds.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function second(?Closure $callback = null): mixed
    {
        return $this->seconds($callback);
    }

    /**
     * Travel forward the given number of seconds.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function seconds(?Closure $callback = null): mixed
    {
        return $this->travelTo(Date::now()->addSeconds($this->value), $callback);
    }

    /**
     * Travel forward the given number of minutes.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function minute(?Closure $callback = null): mixed
    {
        return $this->minutes($callback);
    }

    /**
     * Travel forward the given number of minutes.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function minutes(?Closure $callback = null): mixed
    {
        return $this->travelTo(Date::now()->addMinutes($this->value), $callback);
    }

    /**
     * Travel forward the given number of hours.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function hour(?Closure $callback = null): mixed
    {
        return $this->hours($callback);
    }

    /**
     * Travel forward the given number of hours.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function hours(?Closure $callback = null): mixed
    {
        return $this->travelTo(Date::now()->addHours($this->value), $callback);
    }

    /**
     * Travel forward the given number of days.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function day(?Closure $callback = null): mixed
    {
        return $this->days($callback);
    }

    /**
     * Travel forward the given number of days.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function days(?Closure $callback = null): mixed
    {
        return $this->travelTo(Date::now()->addDays($this->value), $callback);
    }

    /**
     * Travel forward the given number of weeks.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function week(?Closure $callback = null): mixed
    {
        return $this->weeks($callback);
    }

    /**
     * Travel forward the given number of weeks.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function weeks(?Closure $callback = null): mixed
    {
        return $this->travelTo(Date::now()->addWeeks($this->value), $callback);
    }

    /**
     * Travel forward the given number of months.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function month(?Closure $callback = null): mixed
    {
        return $this->months($callback);
    }

    /**
     * Travel forward the given number of months.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function months(?Closure $callback = null): mixed
    {
        return $this->travelTo(Date::now()->addMonths($this->value), $callback);
    }

    /**
     * Travel forward the given number of years.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function year(?Closure $callback = null): mixed
    {
        return $this->years($callback);
    }

    /**
     * Travel forward the given number of years.
     *
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function years(?Closure $callback = null): mixed
    {
        return $this->travelTo(Date::now()->addYears($this->value), $callback);
    }

    /**
     * Travel back to the current time.
     *
     * @return CarbonImmutable
     */
    public static function back(): CarbonInterface
    {
        Carbon::setTestNow();

        return Date::now();
    }

    /**
     * @template TReturn
     *
     * @param null|(Closure(): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    private function travelTo(DateTimeInterface $date, ?Closure $callback): mixed
    {
        if ($callback !== null) {
            return Carbon::withTestNow($date, $callback);
        }

        Carbon::setTestNow($date);

        return null;
    }
}
