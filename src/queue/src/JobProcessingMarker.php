<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use Hypervel\Contracts\Cache\Repository;
use Hypervel\Coroutine\Locker;
use Hypervel\Support\CarbonImmutable;

use function spl_object_id;

/**
 * Share one attempt marker between the job coroutine and timeout monitor.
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

    public function claim(): bool
    {
        return $this->cache->add($this->key, true, CarbonImmutable::now()->addDay());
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
