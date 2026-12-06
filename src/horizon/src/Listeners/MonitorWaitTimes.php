<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Listeners;

use Hypervel\Horizon\Contracts\MetricsRepository;
use Hypervel\Horizon\Events\LongWaitDetected;
use Hypervel\Horizon\WaitTimeCalculator;
use Hypervel\Support\CarbonImmutable;

use function explode;

class MonitorWaitTimes
{
    /**
     * The time at which we last checked if monitoring was due.
     */
    public ?CarbonImmutable $lastMonitored = null;

    /**
     * Create a new listener instance.
     *
     * @param MetricsRepository $metrics the metrics repository implementation
     */
    public function __construct(
        public MetricsRepository $metrics
    ) {
    }

    /**
     * Handle the event.
     */
    public function handle(): void
    {
        if (! $this->dueToMonitor()) {
            return;
        }

        // Here we will calculate the wait time in seconds for each of the queues that
        // the application is working. Then, we will filter the results to find the
        // queues with the longest wait times and raise events for each of these.
        $results = app(WaitTimeCalculator::class)->calculate();

        $long = collect($results)->filter(function ($wait, $queue) {
            $threshold = config()->nullableInteger("horizon.waits.{$queue}", null) ?? 60;

            return $threshold !== 0 && $wait > $threshold;
        });

        // Once we have determined which queues have long wait times we will raise the
        // events for each of the queues. We'll need to separate the connection and
        // queue names into their own strings before we will fire off the events.
        $long->each(function ($wait, $queue) {
            [$connection, $queue] = explode(':', $queue, 2);

            event(new LongWaitDetected($connection, $queue, (int) $wait));
        });
    }

    /**
     * Determine if monitoring is due.
     */
    protected function dueToMonitor(): bool
    {
        // We will keep track of the amount of time between attempting to acquire the
        // lock to monitor the wait times. We only want a single supervisor to run
        // the checks on a given interval so that we don't fire too many events.
        if (! $this->timeToMonitor()) {
            return false;
        }

        $lock = $this->metrics->acquireWaitTimeMonitorLock();

        if (! $lock) {
            return false;
        }

        // Next we will update the monitor timestamp and attempt to acquire a lock to
        // check the wait times. We use Redis to do it in order to have the atomic
        // operation required. This will avoid any deadlocks or race conditions.
        $this->lastMonitored = CarbonImmutable::now();

        return true;
    }

    /**
     * Determine if enough time has elapsed to attempt to monitor.
     */
    protected function timeToMonitor(): bool
    {
        if ($this->lastMonitored === null) {
            return true;
        }

        return CarbonImmutable::now()->gte($this->lastMonitored->addMinute());
    }
}
