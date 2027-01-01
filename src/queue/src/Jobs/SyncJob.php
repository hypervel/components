<?php

declare(strict_types=1);

namespace Hypervel\Queue\Jobs;

use Hypervel\Contracts\Container\Container;

class SyncJob extends Job
{
    /**
     * Create a new job instance.
     */
    public function __construct(
        protected Container $container,
        protected string $payload,
        protected string $connectionName,
        protected string $queue,
        public readonly bool $runsInline = true,
    ) {
    }

    /**
     * Get the number of times the job has been attempted.
     */
    public function attempts(): int
    {
        return 1;
    }

    /**
     * Get the job identifier.
     */
    public function getJobId(): string
    {
        return '';
    }

    /**
     * Get the raw body string for the job.
     */
    public function getRawBody(): string
    {
        return $this->payload;
    }

    /**
     * Get the name of the queue the job belongs to.
     */
    public function getQueue(): string
    {
        return $this->queue;
    }
}
