<?php

declare(strict_types=1);

namespace Hypervel\Queue;

/**
 * Producers and workers must agree on payload fields, lock keys and worker signals.
 *
 * @internal
 */
final readonly class QueueProtocol
{
    public const string DEFAULT_OVERLAP_LOCK_PREFIX = 'hypervel:queue:overlap:';

    /**
     * Create a new queue protocol.
     */
    public function __construct(
        public string $objectJobHandler = CallQueuedHandler::class . '@call',
        public string $logContextKey = 'hypervel:log:context',
        public string $restartSignalKey = 'hypervel:queue:restart',
        public string $queuePausedKeyPrefix = 'hypervel:queue:paused:',
        public string $allQueuesPausedKey = 'hypervel:queues:paused',
        public string $uniqueLockPrefix = 'hypervel:queue:unique:',
        public string $debounceLockPrefix = 'hypervel:queue:debounce:',
        public string $overlapLockPrefix = self::DEFAULT_OVERLAP_LOCK_PREFIX,
        public string $fileFailedJobsLockKey = 'hypervel:queue:failed-jobs',
        public string $uniqueJobCacheStoreContextKey = 'hypervel:queue:unique:cache-store',
        public string $uniqueJobKeyContextKey = 'hypervel:queue:unique:key',
        public string $uniqueJobLockOwnerContextKey = 'hypervel:queue:unique:owner',
    ) {
    }

    /**
     * Get the prefix for individual queue pause signals on a connection.
     */
    public function pausePrefixFor(string $connection): string
    {
        return $this->queuePausedKeyPrefix . $connection . ':';
    }
}
