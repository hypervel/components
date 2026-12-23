<?php

declare(strict_types=1);

namespace Hypervel\Queue\Jobs;

use DateInterval;
use DateTimeInterface;
use Hypervel\Support\Str;
use Throwable;

use function json_encode;

class FakeJob extends Job
{
    /**
     * The delay the job was released with.
     */
    public DateInterval|DateTimeInterface|int $releaseDelay = 0;

    /**
     * The number of attempts made to process the job.
     */
    public int $attempts = 1;

    /**
     * The exception the job failed with.
     */
    public ?Throwable $failedWith = null;

    /**
     * Create a new fake job instance.
     *
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public array $payload = [],
        protected string $connectionName = 'sync',
        protected string $queue = 'default',
    ) {
    }

    /**
     * Get the job identifier.
     */
    public function getJobId(): string
    {
        return once(fn () => (string) Str::uuid());
    }

    /**
     * Get the raw body of the job.
     */
    public function getRawBody(): string
    {
        return json_encode($this->payload, JSON_THROW_ON_ERROR);
    }

    /**
     * Get the decoded body of the job.
     */
    public function payload(): array
    {
        return $this->payload;
    }

    /**
     * Release the job back into the queue after (n) seconds.
     */
    public function release(DateInterval|DateTimeInterface|int $delay = 0): void
    {
        $this->runBeforeReleasingCallbacks();

        $this->released = true;
        $this->releaseDelay = $delay;
    }

    /**
     * Get the number of times the job has been attempted.
     */
    public function attempts(): int
    {
        return $this->attempts;
    }

    /**
     * Delete the job from the queue.
     */
    public function delete(): void
    {
        $this->deleted = true;
    }

    /**
     * Delete the job, call the "failed" method, and raise the failed job event.
     */
    public function fail(?Throwable $e = null): void
    {
        $this->runBeforeFailingCallbacks();

        $this->failed = true;
        $this->failedWith = $e;
    }
}
