<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Queue;

use Carbon\CarbonInterval;
use DateTimeInterface;
use Hypervel\Support\Attributes\BootOnly;

interface Monitor
{
    /**
     * Register a callback to be invoked when a job runs for longer than a given amount of time.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     *
     * @param CarbonInterval|DateTimeInterface|float|int $threshold Milliseconds, or a date/interval
     * @param callable(Job, float): mixed $handler Receives the job and its duration in milliseconds
     */
    #[BootOnly]
    public function whenJobRunsLongerThan(DateTimeInterface|CarbonInterval|float|int $threshold, callable $handler): void;
}
