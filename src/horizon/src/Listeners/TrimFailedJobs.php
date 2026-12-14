<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Listeners;

use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Horizon\Events\MasterSupervisorLooped;
use Hypervel\Horizon\Repositories\RedisJobRepository;
use Hypervel\Support\CarbonImmutable;

use function intdiv;
use function max;

class TrimFailedJobs
{
    /**
     * The last time the recent jobs were trimmed.
     */
    public CarbonImmutable $lastTrimmed;

    /**
     * How many minutes to wait in between each trim.
     */
    public int $frequency = 5040;

    /**
     * Handle the event.
     */
    public function handle(MasterSupervisorLooped $event): void
    {
        if (! isset($this->lastTrimmed)) {
            $this->frequency = max(1, intdiv(
                config()->integer('horizon.trim.failed', RedisJobRepository::DEFAULT_FAILED_JOB_RETENTION),
                12
            ));

            $this->lastTrimmed = CarbonImmutable::now()->subMinutes($this->frequency + 1);
        }

        if ($this->lastTrimmed->lte(CarbonImmutable::now()->subMinutes($this->frequency))) {
            app(JobRepository::class)->trimFailedJobs();

            $this->lastTrimmed = CarbonImmutable::now();
        }
    }
}
