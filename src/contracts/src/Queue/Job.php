<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Queue;

use Throwable;

interface Job
{
    /**
     * Get the UUID of the job.
     */
    public function uuid(): ?string;

    /**
     * Get the job identifier.
     */
    public function getJobId(): int|string|null;

    /**
     * Get the decoded body of the job.
     *
     * @return array<string, mixed>
     */
    public function payload(): array;

    /**
     * Fire the job.
     */
    public function fire(): void;

    /**
     * Release the job back into the queue after the specified delay.
     */
    public function release(int $delay = 0): void;

    /**
     * Determine if the job was released back into the queue.
     */
    public function isReleased(): bool;

    /**
     * Delete the job from the queue.
     */
    public function delete(): void;

    /**
     * Determine if the job has been deleted.
     */
    public function isDeleted(): bool;

    /**
     * Determine if the job has been deleted or released.
     */
    public function isDeletedOrReleased(): bool;

    /**
     * Did the queue confirm that this attempt no longer owned its reservation?
     */
    public function hasLostReservation(): bool;

    /**
     * Get the number of times the job has been attempted.
     */
    public function attempts(): int;

    /**
     * Determine if the job has been marked as a failure.
     */
    public function hasFailed(): bool;

    /**
     * Mark the job as "failed".
     */
    public function markAsFailed(): void;

    /**
     * Delete the job, call the "failed" method, and raise the failed job event.
     */
    public function fail(?Throwable $e = null): void;

    /**
     * Get the number of times to attempt a job.
     */
    public function maxTries(): ?int;

    /**
     * Get the maximum number of exceptions allowed, regardless of attempts.
     */
    public function maxExceptions(): ?int;

    /**
     * Determine if the job should fail when it times out.
     */
    public function shouldFailOnTimeout(): bool;

    /**
     * Get the number of seconds to wait before retrying a job that encountered an uncaught exception.
     *
     * @return null|array<int, int>|int|string
     */
    public function backoff(): array|int|string|null;

    /**
     * Get the number of seconds the job can run.
     */
    public function timeout(): ?int;

    /**
     * Get the timestamp indicating when the job should timeout.
     */
    public function retryUntil(): ?int;

    /**
     * Get the name of the queued job class.
     */
    public function getName(): string;

    /**
     * Get the display name of the queued job class.
     *
     * Resolves the name of "wrapped" jobs such as class-based handlers.
     */
    public function resolveName(): string;

    /**
     * Get the class of the queued job.
     *
     * Resolves the class of "wrapped" jobs such as class-based handlers.
     */
    public function resolveQueuedJobClass(): string;

    /**
     * Get the name of the connection the job belongs to.
     */
    public function getConnectionName(): string;

    /**
     * Get the name of the queue the job belongs to.
     */
    public function getQueue(): string;

    /**
     * Get the raw body string for the job.
     */
    public function getRawBody(): string;
}
