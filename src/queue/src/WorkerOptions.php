<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use function array_map;
use function explode;
use function is_string;
use function str_contains;

class WorkerOptions
{
    /**
     * The number of seconds to wait before retrying a job that encountered an uncaught exception, or a schedule of them.
     *
     * @var int|int[]
     */
    public array|int $backoff;

    /**
     * Create a new worker options instance.
     *
     * @param string $name the name of the worker
     * @param int|int[]|string $backoff the seconds to wait before retrying a failed job, or a schedule as a list or comma-separated string
     * @param float|string $memory the maximum RAM in megabytes or a percentage of PHP's memory limit
     * @param int $timeout the maximum number of seconds a child worker may run
     * @param float $sleep the number of seconds to wait in between polling the queue
     * @param int $maxTries the maximum number of times a job may be attempted
     * @param bool $force indicates if the worker should run in maintenance mode
     * @param bool $stopWhenEmpty indicates if the worker should stop when the queue is empty
     * @param int $maxJobs the maximum number of jobs to run
     * @param int $maxTime the maximum number of seconds a worker may live
     * @param float $rest the number of seconds to rest between jobs
     * @param int $stopWhenEmptyFor the number of seconds without processing a job before stopping
     * @param int $concurrency the number of jobs to process at once
     * @param int $monitorInterval the number of seconds between timeout scans
     * @param array<string, mixed> $coroutineContext context values to seed while each job runs
     */
    public function __construct(
        public string $name = 'default',
        array|int|string $backoff = 0,
        public float|string $memory = 128,
        public int $timeout = 60,
        public float $sleep = 3,
        public int $maxTries = 1,
        public bool $force = false,
        public bool $stopWhenEmpty = false,
        public int $maxJobs = 0,
        public int $maxTime = 0,
        public float $rest = 0,
        public int $stopWhenEmptyFor = 0,
        public int $concurrency = 1,
        public int $monitorInterval = 1,
        public array $coroutineContext = [],
    ) {
        // Console options arrive as strings, where a comma-separated schedule such as Horizon's becomes a list of delays.
        $this->backoff = is_string($backoff)
            ? (str_contains($backoff, ',') ? array_map(intval(...), explode(',', $backoff)) : (int) $backoff)
            : $backoff;
    }
}
