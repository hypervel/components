<?php

declare(strict_types=1);

namespace Hypervel\Queue\Middleware;

use function method_exists;

class SkipIfBatchCancelled
{
    /**
     * Process the job.
     *
     * @param object $job
     */
    public function handle(mixed $job, callable $next): mixed
    {
        if (method_exists($job, 'batch') && $job->batch()?->cancelled()) {
            return null;
        }

        return $next($job);
    }
}
