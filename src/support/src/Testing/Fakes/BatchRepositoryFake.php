<?php

declare(strict_types=1);

namespace Hypervel\Support\Testing\Fakes;

use Closure;
use Hypervel\Bus\Batch;
use Hypervel\Bus\BatchRepository;
use Hypervel\Bus\PendingBatch;
use Hypervel\Bus\UpdatedBatchJobCounts;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;

use function array_values;
use function count;
use function in_array;

class BatchRepositoryFake implements BatchRepository
{
    /**
     * The batches stored in the repository.
     *
     * @var Batch[]
     */
    protected array $batches = [];

    /**
     * Retrieve a list of batches.
     *
     * @return Batch[]
     */
    public function get(int $limit, mixed $before): array
    {
        return $this->batches;
    }

    /**
     * Retrieve information about an existing batch.
     */
    public function find(string $batchId): ?Batch
    {
        return $this->batches[$batchId] ?? null;
    }

    /**
     * Get the fake batch's outstanding retry lookup IDs.
     */
    public function getFailedJobIds(string $batchId): array
    {
        return array_values($this->batches[$batchId]->failedJobIds ?? []);
    }

    /**
     * Determine if the fake batch has an outstanding failure for the job.
     */
    public function hasFailedJob(string $batchId, string $jobId): bool
    {
        return in_array($jobId, $this->getFailedJobIds($batchId), true);
    }

    /**
     * Store a new pending batch.
     */
    public function store(PendingBatch $batch): Batch
    {
        $id = (string) Str::orderedUuid();

        $this->batches[$id] = new BatchFake(
            $id,
            $batch->name,
            count($batch->jobs),
            count($batch->jobs),
            0,
            [],
            $batch->options,
            CarbonImmutable::now(),
            null,
            null
        );

        return $this->batches[$id];
    }

    /**
     * Increment the total number of jobs within the batch.
     */
    public function incrementTotalJobs(string $batchId, int $amount): void
    {
    }

    /**
     * Decrement the total number of pending jobs for the batch.
     */
    public function decrementPendingJobs(string $batchId, string $jobId): ?UpdatedBatchJobCounts
    {
        return isset($this->batches[$batchId]) ? new UpdatedBatchJobCounts : null;
    }

    /**
     * Increment the total number of failed jobs for the batch.
     */
    public function incrementFailedJobs(string $batchId, string $jobId, ?string $retryId = null): ?UpdatedBatchJobCounts
    {
        return isset($this->batches[$batchId]) ? new UpdatedBatchJobCounts : null;
    }

    /**
     * Mark the batch that has the given ID as finished.
     */
    public function markAsFinished(string $batchId): void
    {
        if (isset($this->batches[$batchId])) {
            $this->batches[$batchId]->finishedAt = CarbonImmutable::now();
        }
    }

    /**
     * Cancel the batch that has the given ID.
     */
    public function cancel(string $batchId): void
    {
        if (isset($this->batches[$batchId])) {
            $this->batches[$batchId]->cancel();
        }
    }

    /**
     * Delete the batch that has the given ID.
     */
    public function delete(string $batchId): void
    {
        unset($this->batches[$batchId]);
    }

    /**
     * Execute the given Closure within a storage specific transaction.
     *
     * @template TReturn
     *
     * @param Closure(): TReturn $callback
     * @return TReturn
     */
    public function transaction(Closure $callback): mixed
    {
        return $callback();
    }

    /**
     * Rollback the last database transaction for the connection.
     */
    public function rollBack(): void
    {
    }
}
