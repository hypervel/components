<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Carbon\CarbonInterval;
use DateInterval;
use DateTimeInterface;
use Hypervel\Support\Facades\Date;
use InvalidArgumentException;

use function ceil;
use function is_int;
use function is_null;
use function max;
use function microtime;
use function number_format;
use function time;

trait InteractsWithTime
{
    /**
     * An elapsed delay is ready immediately.
     */
    protected function secondsUntil(DateInterval|DateTimeInterface|int $delay): int
    {
        $delay = $this->parseDateInterval($delay);

        return $delay instanceof DateTimeInterface
            ? max(0, $delay->getTimestamp() - $this->currentTime())
            : (int) $delay;
    }

    /**
     * Never turn a deadline into zero, which can mean a permanent lock.
     * Each caller defines its own range for explicit integer lifetimes.
     */
    protected function expirySeconds(DateInterval|DateTimeInterface|int $expiry): int
    {
        if (is_int($expiry)) {
            return $expiry;
        }

        $seconds = $this->secondsUntilDeadline($expiry);

        if ($seconds < 1) {
            throw new InvalidArgumentException('The expiry must be in the future.');
        }

        return $seconds;
    }

    private function secondsUntilDeadline(DateInterval|DateTimeInterface $expiry): int
    {
        $now = Date::now();
        $deadline = $expiry instanceof DateInterval ? $now->add($expiry) : $expiry;

        return $deadline->getTimestamp() - $now->getTimestamp()
            + (int) ($deadline->getMicrosecond() > $now->getMicrosecond());
    }

    /**
     * Get the "available at" UNIX timestamp.
     */
    protected function availableAt(DateInterval|DateTimeInterface|int|null $delay = 0): int
    {
        $delay = $this->parseDateInterval($delay);

        if (is_int($delay)) {
            return $this->timestampForDelay($delay);
        }

        $now = Date::now();
        $target = Date::instance($delay);

        return $target > $now
            ? $target->ceilSecond()->getTimestamp()
            : $target->getTimestamp();
    }

    /**
     * If the given value is an interval, convert it to a DateTime instance.
     */
    protected function parseDateInterval(DateInterval|DateTimeInterface|int|null $delay): DateTimeInterface|int
    {
        if (is_null($delay)) {
            return 0;
        }

        if ($delay instanceof DateInterval) {
            $delay = Date::now()->add($delay);
        }

        return $delay;
    }

    /**
     * Get the current system time as a UNIX timestamp.
     */
    protected function currentTime(): int
    {
        return $this->timestampForDelay(0);
    }

    /**
     * Round only future deadlines up to the next whole second.
     */
    private function timestampForDelay(int $delay): int
    {
        $factory = Date::getFacadeRoot();

        // Only the live clock can skip the date factory. Rounding down would shorten a positive delay.
        if ($factory::class === DateFactory::class && DateFactory::usesDefault() && ! CarbonImmutable::hasTestNow()) {
            return ($delay > 0 ? (int) ceil(microtime(true)) : time()) + $delay;
        }

        $now = $factory->now();
        $timestamp = $now->getTimestamp() + $delay;

        return $delay > 0 && $now->format('u') !== '000000' ? $timestamp + 1 : $timestamp;
    }

    /**
     * Given a start time, format the total run time for human readability.
     */
    protected function runTimeForHumans(float $startTime, ?float $endTime = null): string
    {
        $endTime ??= microtime(true);

        $runTime = ($endTime - $startTime) * 1000;

        return $runTime > 1000
            ? CarbonInterval::milliseconds($runTime)->cascade()->forHumans(short: true)
            : number_format($runTime, 2) . 'ms';
    }
}
