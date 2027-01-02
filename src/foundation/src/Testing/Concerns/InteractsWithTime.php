<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Hypervel\Foundation\Testing\Wormhole;
use Hypervel\Support\Carbon;
use Hypervel\Support\Facades\Date;

trait InteractsWithTime
{
    /**
     * Freeze time.
     *
     * @template TReturn
     *
     * @param null|(Closure(CarbonImmutable): TReturn) $callback
     * @return ($callback is null ? CarbonImmutable : TReturn)
     */
    public function freezeTime(?Closure $callback = null): mixed
    {
        $now = Date::now();

        if ($callback === null) {
            $this->travelTo($now);

            return $now;
        }

        return $this->travelTo($now, $callback);
    }

    /**
     * Freeze time at the beginning of the current second.
     *
     * @template TReturn
     *
     * @param null|(Closure(CarbonImmutable): TReturn) $callback
     * @return ($callback is null ? CarbonImmutable : TReturn)
     */
    public function freezeSecond(?Closure $callback = null): mixed
    {
        $now = Date::now()->startOfSecond();

        if ($callback === null) {
            $this->travelTo($now);

            return $now;
        }

        return $this->travelTo($now, $callback);
    }

    /**
     * Begin travelling to another time.
     */
    public function travel(int $value): Wormhole
    {
        return new Wormhole($value);
    }

    /**
     * Travel to another time.
     *
     * @template TReturn
     * @template TDate of DateTimeInterface|Closure|string|null
     *
     * @param TDate $date
     * @param null|(Closure(TDate): TReturn) $callback
     * @return ($callback is null ? null : TReturn)
     */
    public function travelTo(DateTimeInterface|Closure|string|null $date, ?Closure $callback = null): mixed
    {
        if ($callback !== null) {
            return Carbon::withTestNow($date, static fn () => $callback($date));
        }

        Carbon::setTestNow($date);

        return null;
    }

    /**
     * Travel back to the current time.
     *
     * @return CarbonImmutable
     */
    public function travelBack(): CarbonInterface
    {
        return Wormhole::back();
    }
}
