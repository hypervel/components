<?php

declare(strict_types=1);

namespace Hypervel\Support\Testing\Fakes;

use Hypervel\Bus\Batch;
use Hypervel\Bus\UpdatedBatchJobCounts;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Enumerable;
use Throwable;

use function in_array;

class BatchFake extends Batch
{
    /**
     * The jobs that have been added to the batch.
     *
     * @var list<mixed>
     */
    public array $added = [];

    /**
     * Indicates if the batch has been deleted.
     */
    public bool $deleted = false;

    /**
     * Create a new batch instance.
     *
     * @param array<int, string> $failedJobIds
     * @param array<string, mixed> $options
     */
    public function __construct(
        public string $id,
        public string $name,
        public int $totalJobs,
        public int $pendingJobs,
        public int $failedJobs,
        array $failedJobIds,
        public array $options,
        public CarbonImmutable $createdAt,
        public ?CarbonImmutable $cancelledAt = null,
        public ?CarbonImmutable $finishedAt = null
    ) {
        $this->failedJobIds = $failedJobIds;
    }

    /**
     * Determine if the job ID is one of the fake batch's failed job IDs.
     */
    public function hasFailedJob(string $jobId): bool
    {
        return in_array($jobId, $this->failedJobIds, true);
    }

    /**
     * Get a fresh instance of the batch represented by this ID.
     */
    public function fresh(): static
    {
        return $this;
    }

    /**
     * Add additional jobs to the batch.
     *
     * @param array<array-key, mixed>|Enumerable<array-key, mixed>|object $jobs
     */
    public function add(array|object $jobs): static
    {
        $jobs = Collection::wrap($jobs);

        foreach ($jobs as $job) {
            $this->added[] = $job;
        }

        $this->totalJobs += $jobs->count();

        return $this;
    }

    /**
     * Record that a job within the batch finished successfully, executing any callbacks if necessary.
     */
    public function recordSuccessfulJob(string $jobId): void
    {
    }

    /**
     * Decrement the pending jobs for the batch.
     */
    public function decrementPendingJobs(string $jobId): UpdatedBatchJobCounts
    {
        return new UpdatedBatchJobCounts;
    }

    /**
     * Record that a job within the batch failed to finish successfully, executing any callbacks if necessary.
     */
    public function recordFailedJob(string $jobId, ?Throwable $e, ?string $retryId = null): void
    {
    }

    /**
     * Increment the failed jobs for the batch.
     */
    public function incrementFailedJobs(string $jobId, ?string $retryId = null): UpdatedBatchJobCounts
    {
        return new UpdatedBatchJobCounts;
    }

    /**
     * Cancel the batch.
     */
    public function cancel(?Throwable $exception = null): void
    {
        $this->cancelledAt = CarbonImmutable::now();
    }

    /**
     * Delete the batch from storage.
     */
    public function delete(): void
    {
        $this->deleted = true;
    }

    /**
     * Determine if the batch has been deleted.
     */
    public function deleted(): bool
    {
        return $this->deleted;
    }
}
