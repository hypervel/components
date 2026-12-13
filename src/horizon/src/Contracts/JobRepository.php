<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Contracts;

use Hypervel\Horizon\JobPayload;
use Hypervel\Support\Collection;
use stdClass;
use Throwable;

interface JobRepository
{
    /**
     * Get the next job ID that should be assigned.
     */
    public function nextJobId(): string;

    /**
     * Get the total count of recent jobs.
     */
    public function totalRecent(): int;

    /**
     * Get the total count of failed jobs.
     */
    public function totalFailed(): int;

    /**
     * Get a chunk of recent jobs.
     *
     * @return Collection<int, stdClass>
     */
    public function getRecent(?int $afterIndex = null): Collection;

    /**
     * Get a chunk of failed jobs.
     *
     * @return Collection<int, stdClass>
     */
    public function getFailed(?int $afterIndex = null): Collection;

    /**
     * Get a chunk of pending jobs.
     *
     * @return Collection<int, stdClass>
     */
    public function getPending(?int $afterIndex = null): Collection;

    /**
     * Get a chunk of completed jobs.
     *
     * @return Collection<int, stdClass>
     */
    public function getCompleted(?int $afterIndex = null): Collection;

    /**
     * Get a chunk of silenced jobs.
     *
     * @return Collection<int, stdClass>
     */
    public function getSilenced(?int $afterIndex = null): Collection;

    /**
     * Get the count of recent jobs.
     */
    public function countRecent(): int;

    /**
     * Get the count of failed jobs.
     */
    public function countFailed(): int;

    /**
     * Get the count of pending jobs.
     */
    public function countPending(): int;

    /**
     * Get the count of completed jobs.
     */
    public function countCompleted(): int;

    /**
     * Get the count of silenced jobs.
     */
    public function countSilenced(): int;

    /**
     * Get the count of the recently failed jobs.
     */
    public function countRecentlyFailed(): int;

    /**
     * Retrieve the jobs with the given IDs.
     *
     * @param array<int, string> $ids
     * @return Collection<int, stdClass>
     */
    public function getJobs(array $ids, int $indexFrom = 0): Collection;

    /**
     * Insert the job into storage.
     */
    public function pushed(string $connection, string $queue, JobPayload $payload): void;

    /**
     * Mark the job as reserved.
     */
    public function reserved(string $connection, string $queue, JobPayload $payload): void;

    /**
     * Mark the job as released / pending.
     */
    public function released(string $connection, string $queue, JobPayload $payload, int $delay = 0): void;

    /**
     * Mark the job as completed and monitored.
     */
    public function remember(string $connection, string $queue, JobPayload $payload): void;

    /**
     * Mark the given jobs as released / pending.
     *
     * @param Collection<array-key, JobPayload> $payloads
     */
    public function migrated(string $connection, string $queue, Collection $payloads): void;

    /**
     * Handle the storage of a completed job.
     */
    public function completed(JobPayload $payload, bool $failed = false, bool $silenced = false): void;

    /**
     * Delete the given monitored jobs by IDs.
     *
     * @param array<int, string> $ids
     */
    public function deleteMonitored(array $ids): void;

    /**
     * Trim the recent job list.
     */
    public function trimRecentJobs(): void;

    /**
     * Trim the failed job list.
     */
    public function trimFailedJobs(): void;

    /**
     * Trim the monitored job list.
     */
    public function trimMonitoredJobs(): void;

    /**
     * Find a failed job by ID.
     */
    public function findFailed(string $id): ?stdClass;

    /**
     * Mark the job as failed.
     */
    public function failed(Throwable $exception, string $connection, string $queue, JobPayload $payload): void;

    /**
     * Store the retry job ID on the original job record.
     */
    public function storeRetryReference(string $id, string $retryId): void;

    /**
     * Delete a failed job by ID.
     */
    public function deleteFailed(string $id): int;

    /**
     * Delete pending and reserved jobs for a queue, optionally on one connection.
     */
    public function purge(string $queue, ?string $connection = null): int;
}
