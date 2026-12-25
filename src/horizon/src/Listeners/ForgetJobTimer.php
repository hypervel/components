<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Listeners;

use Hypervel\Horizon\Events\JobReleased;
use Hypervel\Horizon\Stopwatch;
use Hypervel\Queue\Events\JobExceptionOccurred;
use Hypervel\Queue\Events\JobFailed;

class ForgetJobTimer
{
    /**
     * Create a new listener instance.
     *
     * @param Stopwatch $watch the stopwatch instance
     */
    public function __construct(
        public Stopwatch $watch
    ) {
    }

    /**
     * Handle the event.
     */
    public function handle(JobExceptionOccurred|JobFailed|JobReleased $event): void
    {
        $jobId = $event instanceof JobReleased ? $event->payload->id() : $event->job->getJobId();

        if ($jobId !== null) {
            $this->watch->forget((string) $jobId);
        }
    }
}
