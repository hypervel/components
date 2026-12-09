<?php

declare(strict_types=1);

namespace Hypervel\Bus;

use Hypervel\Container\Container;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Hypervel\Support\Testing\Fakes\BatchFake;

trait Batchable
{
    use InteractsWithQueueOutbox;

    /**
     * The batch ID (if applicable).
     */
    public ?string $batchId = null;

    /**
     * The logical position shared by all deliveries of a batched chain successor or failover job.
     *
     * @internal
     */
    public ?string $batchPositionId = null;

    /**
     * The fake batch, if applicable.
     */
    private ?BatchFake $fakeBatch = null;

    /**
     * Get the batch instance for the job, if applicable.
     */
    public function batch(): ?Batch
    {
        if ($this->fakeBatch) {
            return $this->fakeBatch;
        }

        if ($this->batchId !== null && $this->batchId !== '') {
            return Container::getInstance()->make(BatchRepository::class)->find($this->batchId);
        }

        return null;
    }

    /**
     * Determine if the batch is still active and processing.
     */
    public function batching(): bool
    {
        $batch = $this->batch();

        if (! $batch || $batch->cancelled() || $batch->loadMissingJobCounts() === null) {
            return false;
        }

        // Unlike Laravel, a failed job retried after its batch finished still belongs to the batch, so it does its work.
        return ! $batch->finished()
            || (($jobId = Batch::jobIdForCommand($this)) !== null && $batch->hasFailedJob($jobId));
    }

    /**
     * Set the batch ID on the job.
     *
     * @return $this
     */
    public function withBatchId(string $batchId): static
    {
        $this->batchId = $batchId;

        return $this;
    }

    /**
     * Indicate that the job should use a fake batch.
     *
     * @param array<int, string> $failedJobIds
     * @param array<string, mixed> $options
     * @return array{0: $this, 1: BatchFake}
     */
    public function withFakeBatch(
        string $id = '',
        string $name = '',
        int $totalJobs = 0,
        int $pendingJobs = 0,
        int $failedJobs = 0,
        array $failedJobIds = [],
        array $options = [],
        ?CarbonImmutable $createdAt = null,
        ?CarbonImmutable $cancelledAt = null,
        ?CarbonImmutable $finishedAt = null,
    ): array {
        $this->fakeBatch = new BatchFake(
            $id === '' ? (string) Str::uuid() : $id,
            $name,
            $totalJobs,
            $pendingJobs,
            $failedJobs,
            $failedJobIds,
            $options,
            $createdAt ?? CarbonImmutable::now(),
            $cancelledAt,
            $finishedAt,
        );

        return [$this, $this->fakeBatch];
    }
}
