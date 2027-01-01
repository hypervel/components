<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use Hypervel\Contracts\Cache\Repository;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Coroutine\Locker;
use Hypervel\Queue\Jobs\RedisJob;

use function is_string;
use function spl_object_id;

/**
 * Coordinate cleanup for one attempt across its job coroutine and timeout monitor.
 */
class JobProcessingMarker
{
    protected bool $cleared = false;

    protected readonly string $lockKey;

    /**
     * Create the cleanup state for a processing marker.
     */
    public function __construct(
        protected readonly Repository $cache,
        protected readonly string $key,
    ) {
        $this->lockKey = 'queue.processing-marker:' . spl_object_id($this);
    }

    /**
     * @return array{string, ?string} current and preceding marker keys for this delivery
     */
    public static function keys(Job $job): array
    {
        $attempt = $job->attempts();
        if ($job instanceof RedisJob) {
            // Release and expiry move the reserved body back to the ready queue.
            $previous = $attempt > 1 ? ($job->payload()['hypervel:reservation'] ?? null) : null;

            return [
                'job-processing:' . $job->reservationToken,
                is_string($previous) ? 'job-processing:' . $previous : null,
            ];
        }

        $prefix = 'job-processing:' . $job->uuid() . ':' . $job->getJobId() . ':';

        return [$prefix . $attempt, $attempt > 1 ? $prefix . ($attempt - 1) : null];
    }

    /**
     * Clear the marker before allowing another attempt to become visible.
     */
    public function clear(): void
    {
        while (! $this->cleared) {
            if (! Locker::lock($this->lockKey)) {
                continue;
            }

            try {
                $this->cache->forget($this->key);

                $this->cleared = true;
            } finally {
                Locker::unlock($this->lockKey);
            }
        }
    }
}
