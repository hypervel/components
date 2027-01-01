<?php

declare(strict_types=1);

namespace Hypervel\Queue\Jobs;

use Hypervel\Contracts\Container\Container;
use Hypervel\Support\Attributes\Unsupported;
use LogicException;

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

    #[Unsupported('Use a persistent queue for jobs that need redelivery.')]
    public function release(int $delay = 0): never
    {
        throw new LogicException('The sync, deferred and background queues cannot release jobs. Use a persistent queue for retries.');
    }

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
}
