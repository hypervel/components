<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use DateInterval;
use DateTimeInterface;
use Hypervel\Bus\DispatchLockContext;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Queue\ClearableQueue;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Contracts\Queue\PublishesOutboxMessages;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Database\DetectsConcurrencyErrors;
use Hypervel\Database\DetectsLostConnections;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\QueryException;
use Hypervel\Queue\Concerns\EnqueuesPreparedBatches;
use Hypervel\Queue\Concerns\InsertsDatabaseRows;
use Hypervel\Queue\Jobs\DatabaseJob;
use Hypervel\Queue\Jobs\DatabaseJobRecord;
use Hypervel\Queue\Jobs\InspectedJob;
use Hypervel\Queue\Outbox\OutboxBatchResult;
use Hypervel\Queue\Outbox\OutboxMessage;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use LogicException;
use Throwable;
use UnitEnum;

use function array_any;
use function array_column;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function is_object;
use function max;

/**
 * @phpstan-import-type PreparedBatchJob from Queue
 */
class DatabaseQueue extends Queue implements ClearableQueue, PublishesOutboxMessages
{
    use EnqueuesPreparedBatches;
    use DetectsConcurrencyErrors;
    use DetectsLostConnections;
    use InsertsDatabaseRows;

    public const int DEFAULT_RETRY_AFTER = 60;

    /**
     * Create a new database queue instance.
     *
     * @param ConnectionResolverInterface $resolver the database connection resolver instance
     * @param null|string $connection the database connection that holds the jobs
     * @param string $table the database table that holds the jobs
     * @param string $default the name of the default queue
     * @param int $retryAfter the expiration time of a job
     */
    public function __construct(
        protected ConnectionResolverInterface $resolver,
        protected ?string $connection,
        protected string $table,
        protected string $default = 'default',
        protected int $retryAfter = self::DEFAULT_RETRY_AFTER,
        protected bool $dispatchAfterCommit = false
    ) {
        ConnectionName::requireWritable($connection);
    }

    /**
     * Get the size of the queue.
     */
    public function size(UnitEnum|string|null $queue = null): int
    {
        return $this->getDatabase()->table($this->table)
            ->where('queue', $this->getQueue($queue))
            ->count();
    }

    /**
     * Get the number of pending jobs.
     */
    public function pendingSize(UnitEnum|string|null $queue = null): int
    {
        return $this->getDatabase()->table($this->table)
            ->where('queue', $this->getQueue($queue))
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $this->currentTime())
            ->count();
    }

    /**
     * Get the number of delayed jobs.
     */
    public function delayedSize(UnitEnum|string|null $queue = null): int
    {
        return $this->getDatabase()->table($this->table)
            ->where('queue', $this->getQueue($queue))
            ->whereNull('reserved_at')
            ->where('available_at', '>', $this->currentTime())
            ->count();
    }

    /**
     * Get the number of reserved jobs.
     */
    public function reservedSize(UnitEnum|string|null $queue = null): int
    {
        return $this->getDatabase()->table($this->table)
            ->where('queue', $this->getQueue($queue))
            ->whereNotNull('reserved_at')
            ->count();
    }

    /**
     * Get the number of jobs across every queue.
     */
    public function totalSize(): int
    {
        return $this->getDatabase()->table($this->table)->count();
    }

    /**
     * Get the number of pending jobs across every queue.
     */
    public function totalPendingSize(): int
    {
        return $this->getDatabase()->table($this->table)
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $this->currentTime())
            ->count();
    }

    /**
     * Get the number of delayed jobs across every queue.
     */
    public function totalDelayedSize(): int
    {
        return $this->getDatabase()->table($this->table)
            ->whereNull('reserved_at')
            ->where('available_at', '>', $this->currentTime())
            ->count();
    }

    /**
     * Get the number of reserved jobs across every queue.
     */
    public function totalReservedSize(): int
    {
        return $this->getDatabase()->table($this->table)
            ->whereNotNull('reserved_at')
            ->count();
    }

    /**
     * Get the pending jobs for the given queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function pendingJobs(UnitEnum|string|null $queue = null): Collection
    {
        return $this->getDatabase()->table($this->table)
            ->where('queue', $this->getQueue($queue))
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $this->currentTime())
            ->get()
            ->map(fn ($record) => InspectedJob::fromPayload(
                $record->payload,
                $record->attempts,
                $record->queue,
                $record->id,
            ));
    }

    /**
     * Get the delayed jobs for the given queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function delayedJobs(UnitEnum|string|null $queue = null): Collection
    {
        return $this->getDatabase()->table($this->table)
            ->where('queue', $this->getQueue($queue))
            ->whereNull('reserved_at')
            ->where('available_at', '>', $this->currentTime())
            ->get()
            ->map(fn ($record) => InspectedJob::fromPayload(
                $record->payload,
                $record->attempts,
                $record->queue,
                $record->id,
            ));
    }

    /**
     * Get the reserved jobs for the given queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function reservedJobs(UnitEnum|string|null $queue = null): Collection
    {
        return $this->getDatabase()->table($this->table)
            ->where('queue', $this->getQueue($queue))
            ->whereNotNull('reserved_at')
            ->get()
            ->map(fn ($record) => InspectedJob::fromPayload(
                $record->payload,
                $record->attempts,
                $record->queue,
                $record->id,
            ));
    }

    /**
     * Get all pending jobs across every queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function allPendingJobs(): Collection
    {
        return $this->getDatabase()->table($this->table)
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $this->currentTime())
            ->get()
            ->map(fn ($record) => InspectedJob::fromPayload(
                $record->payload,
                $record->attempts,
                $record->queue,
                $record->id,
            ));
    }

    /**
     * Get all delayed jobs across every queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function allDelayedJobs(): Collection
    {
        return $this->getDatabase()->table($this->table)
            ->whereNull('reserved_at')
            ->where('available_at', '>', $this->currentTime())
            ->get()
            ->map(fn ($record) => InspectedJob::fromPayload(
                $record->payload,
                $record->attempts,
                $record->queue,
                $record->id,
            ));
    }

    /**
     * Get all reserved jobs across every queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function allReservedJobs(): Collection
    {
        return $this->getDatabase()->table($this->table)
            ->whereNotNull('reserved_at')
            ->get()
            ->map(fn ($record) => InspectedJob::fromPayload(
                $record->payload,
                $record->attempts,
                $record->queue,
                $record->id,
            ));
    }

    /**
     * Get the creation timestamp of the oldest pending job, excluding delayed jobs.
     */
    public function creationTimeOfOldestPendingJob(UnitEnum|string|null $queue = null): ?int
    {
        return $this->getDatabase()->table($this->table)
            ->where('queue', $this->getQueue($queue))
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $this->currentTime())
            ->oldest('available_at')
            ->value('available_at');
    }

    /**
     * Push a new job onto the queue.
     */
    public function push(object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        $this->ensureForwardedBatchCanBeStored($job);
        $queue = $this->normalizeQueue($queue);

        return $this->enqueueUsing(
            $job,
            $this->createPayload($job, $this->getQueue($queue), $data),
            $queue,
            null,
            static function (DatabaseQueue $owner, string $payload, ?string $queue) use ($job) {
                $id = $owner->pushToDatabase($queue, $payload);
                $owner->addStoredJobRollbackCallback($job);

                return $id;
            }
        );
    }

    /**
     * Push a raw payload onto the queue.
     */
    public function pushRaw(string $payload, UnitEnum|string|null $queue = null, array $options = []): mixed
    {
        return $this->pushToDatabase($queue, $payload);
    }

    /**
     * Push a new job onto the queue after (n) seconds.
     */
    public function later(DateInterval|DateTimeInterface|int $delay, object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        $this->ensureForwardedBatchCanBeStored($job);
        $queue = $this->normalizeQueue($queue);

        return $this->enqueueUsing(
            $job,
            $this->createPayload($job, $this->getQueue($queue), $data, $delay),
            $queue,
            $delay,
            static function (
                DatabaseQueue $owner,
                string $payload,
                ?string $queue,
                DateInterval|DateTimeInterface|int $delay
            ) use ($job) {
                $id = $owner->pushToDatabase($queue, $payload, $delay);
                $owner->addStoredJobRollbackCallback($job);

                return $id;
            }
        );
    }

    /**
     * Prepare the payload and delay for each of the given jobs.
     *
     * @param array<int, object|string> $jobs
     * @return array<int, PreparedBatchJob>
     */
    protected function prepareBatchJobs(array $jobs, mixed $data, ?string $queue): array
    {
        return parent::prepareBatchJobs($jobs, $data, $this->getQueue($queue));
    }

    /**
     * Insert a prepared batch and raise its queue lifecycle events.
     *
     * @param array<int, PreparedBatchJob> $jobs
     */
    protected function enqueueBatch(array $jobs, ?string $queue): mixed
    {
        return $this->writePreparedJobs($jobs, $queue, null);
    }

    /**
     * Preserve custom bulk writers when their acknowledgement details are unavailable.
     *
     * @param array<int, PreparedBatchJob> $jobs
     */
    protected function publishPreparedBatch(array $jobs, ?string $queue, ?BatchEnqueueAttempt $attempt): mixed
    {
        if ($attempt === null || $this->usesCustomBatchWriter(self::class, 'enqueueBatch')) {
            $attempt?->attempting(array_keys($jobs));
            $result = $this->enqueueBatch(array_values($jobs), $queue);
            $attempt?->accepted(array_keys($jobs));

            return $result;
        }

        return $this->writePreparedJobs($jobs, $queue, $attempt);
    }

    /**
     * Insert the group and confirm storage before notifying listeners.
     *
     * @param array<int, PreparedBatchJob> $jobs
     */
    protected function writePreparedJobs(array $jobs, ?string $queue, ?BatchEnqueueAttempt $attempt): mixed
    {
        $sendAttempted = false;

        try {
            foreach ($jobs as $index => $job) {
                $jobs[$index]['payload'] = $this->finalizePayloadForQueueing(
                    $queue,
                    $job['job'],
                    $job['payload'],
                    $job['delay'],
                );
            }

            // Every payload must be final before any batch member begins its
            // existing JobQueueing lifecycle or the database write.
            foreach ($jobs as $index => $job) {
                $this->raiseJobQueueingEvent($queue, $job['job'], $job['payload'], $job['delay']);
                $jobs[$index]['storedPayload'] = $this->preparePayloadForPush($job['job'], $job['payload'], $queue);
            }

            $now = $this->availableAt();
            $connection = $this->getDatabase();
            $storedQueue = $this->getQueue($queue);
            $rows = array_map(fn (array $job): array => $this->buildDatabaseRecord(
                $storedQueue,
                $job['storedPayload'],
                $job['delay'] !== null ? $this->availableAt($job['delay']) : $now,
            ), $jobs);

            $sendAttempted = true;
            if ($attempt !== null && $attempt->batchTransactionConnection === null) {
                // A query listener can throw after an independent insert has committed.
                $attempt->attempting(array_keys($jobs));
            }
            // @phpstan-ignore argument.type (only nonempty groups reach the writer)
            $this->insertDatabaseRows($connection, $this->table, $rows);

            $attempt?->accepted(array_keys($jobs));
            foreach ($jobs as $job) {
                $this->addStoredJobRollbackCallback($job['job'], $connection);
            }

            $result = true;
        } catch (Throwable $exception) {
            $this->notifyBatchMembersOfFailure(
                $jobs,
                fn (array $job) => $this->raiseJobQueueingFailedEvent($queue, $job['job'], $job['payload'], $job['delay'], $exception, $sendAttempted),
            );

            throw $exception;
        }

        foreach ($jobs as $job) {
            $this->acceptDispatchLocks($job['job']);
        }

        $exception = $this->notifyBatchMembers(
            $jobs,
            fn (array $job) => $this->handlePayloadPushed($job['storedPayload'], $queue),
            fn (array $job) => $this->raiseJobQueuedEvent($queue, null, $job['job'], $job['payload'], $job['delay']),
        );

        if ($exception !== null) {
            throw $exception;
        }

        return $result;
    }

    /**
     * Release accepted dispatch locks if their stored job is rolled back.
     */
    protected function addStoredJobRollbackCallback(object|string $job, ?ConnectionInterface $connection = null): void
    {
        $snapshot = is_object($job) ? DispatchLockContext::snapshot($job) : null;

        if ($snapshot === null) {
            return;
        }

        $connection ??= $this->getDatabase();

        if ($connection->transactionLevel() > 0) {
            /** @var DatabaseTransactionsManager $transactions */
            $transactions = $this->container->make('db.transactions');
            $transactions->addCallbackForRollback(
                static fn () => DispatchLockContext::releaseSnapshot($snapshot),
                $connection->getNameWithReadWriteType() ?? '',
            );
        }
    }

    /**
     * Publish a raw outbox batch atomically across its logical queues.
     *
     * @param list<OutboxMessage> $messages
     */
    public function publishOutboxMessages(array $messages): OutboxBatchResult
    {
        if ($messages === []) {
            return new OutboxBatchResult;
        }

        try {
            $connection = $this->getDatabase();
            $now = $this->currentTime();
            $rows = [];

            foreach ($messages as $message) {
                $rows[] = $this->buildDatabaseRecord(
                    $this->getQueue($message->queue),
                    $message->payload,
                    max($now, $message->deliverAt ?? $now),
                );
            }

            $this->insertDatabaseRows($connection, $this->table, $rows);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return new OutboxBatchResult(failure: $exception);
        }

        return new OutboxBatchResult(array_column($messages, 'id'));
    }

    /**
     * Release a reserved job back onto the queue after (n) seconds.
     */
    public function release(string $queue, DatabaseJobRecord $job, int $delay): mixed
    {
        return $this->pushToDatabase($queue, $job->payload, $delay, $job->attempts);
    }

    /**
     * Push a raw payload to the database with a given delay of (n) seconds.
     */
    protected function pushToDatabase(UnitEnum|string|null $queue, string $payload, DateInterval|DateTimeInterface|int $delay = 0, int $attempts = 0): mixed
    {
        return $this->getDatabase()->table($this->table)->insertGetId($this->buildDatabaseRecord(
            $this->getQueue($queue),
            $payload,
            $this->availableAt($delay),
            $attempts
        ));
    }

    /**
     * Create an array to insert for the given job.
     *
     * @return array<string, mixed>
     */
    protected function buildDatabaseRecord(?string $queue, string $payload, int $availableAt, int $attempts = 0): array
    {
        return [
            'queue' => $queue,
            'attempts' => $attempts,
            'reserved_at' => null,
            'available_at' => $availableAt,
            'created_at' => $this->currentTime(),
            'payload' => $payload,
        ];
    }

    /**
     * Pop the next job off of the queue.
     *
     * @throws Throwable
     */
    public function pop(UnitEnum|string|null $queue = null): ?Job
    {
        $queue = $this->normalizeQueue($queue);

        // Keep the logical name on the job so reservation and release each forward it once.
        $queue = $queue === null || $queue === '' ? $this->default : $queue;
        $database = $this->getDatabase();
        $transactionLevel = $database->transactionLevel();
        /** @var null|DatabaseJobRecord $jobRecord */
        $jobRecord = null;
        /** @var null|DatabaseJobRecord $selectedRecord */
        $selectedRecord = null;

        try {
            return $database->transaction(function () use ($queue, &$jobRecord, &$selectedRecord) {
                if ($jobRecord = $this->getNextAvailableJob($queue)) {
                    // Reserving changes the record before its update runs. If the update
                    // fails, the row still holds these values and is deleted by them.
                    $selectedRecord = clone $jobRecord;
                    $job = $this->marshalJob($queue, $jobRecord);

                    // A commit or completion callback failure does not make this job invalid.
                    $jobRecord = null;

                    return $job;
                }
            });
        } catch (QueryException $exception) {
            // Recovery requires our transaction to have unwound. Transient database
            // failures leave the job available for another reservation attempt.
            // Non-query callback failures do not establish an invalid job record.
            // Observers can run their own failing SQL, so match the reservation update.
            if ($jobRecord !== null
                && $database->transactionLevel() === $transactionLevel
                && ! $this->causedByConcurrencyError($exception)
                && ! $this->causedByLostConnection($exception)
                && $this->causedByReservationQuery($exception, $database, $jobRecord)) {
                try {
                    (new DatabaseJob(
                        $this->container,
                        $this,
                        // @phpstan-ignore argument.type (the selected record is cloned from the job record checked above)
                        $selectedRecord,
                        $this->connectionName,
                        $queue
                    ))->fail($exception);
                } catch (Throwable $cleanupException) {
                    if (Coroutine::causedByCancellation($cleanupException)) {
                        throw $cleanupException;
                    }

                    // Preserve the original reservation failure if failing the job also fails.
                }
            }

            throw $exception;
        }
    }

    /**
     * Get the next available job for the queue.
     */
    protected function getNextAvailableJob(?string $queue): ?DatabaseJobRecord
    {
        $job = $this->getDatabase()->table($this->table)
            ->lock($this->getLockForPopping())
            ->where('queue', $this->getQueue($queue))
            ->where(function ($query) {
                $this->isAvailable($query);
                $this->isReservedButExpired($query);
            })
            ->orderBy('id', 'asc')
            ->first();

        return $job ? new DatabaseJobRecord((object) $job) : null;
    }

    /**
     * Get the lock required for popping the next job.
     */
    protected function getLockForPopping(): bool|string
    {
        return $this->getDatabase()->supportsSkipLocked()
            ? 'FOR UPDATE SKIP LOCKED'
            : true;
    }

    /**
     * Modify the query to check for available jobs.
     */
    protected function isAvailable(Builder $query): void
    {
        $query->where(function ($query) {
            $query->whereNull('reserved_at')
                ->where('available_at', '<=', $this->currentTime());
        });
    }

    /**
     * Modify the query to check for jobs that are reserved but have expired.
     */
    protected function isReservedButExpired(Builder $query): void
    {
        $expiration = CarbonImmutable::now()->subSeconds($this->retryAfter)->getTimestamp();

        $query->orWhere(function ($query) use ($expiration) {
            $query->where('reserved_at', '<=', $expiration);
        });
    }

    /**
     * Marshal the reserved job into a DatabaseJob instance.
     */
    protected function marshalJob(string $queue, DatabaseJobRecord $job): DatabaseJob
    {
        $job = $this->markJobAsReserved($job);

        return new DatabaseJob(
            $this->container,
            $this,
            $job,
            $this->connectionName,
            $queue
        );
    }

    /**
     * Mark the given job ID as reserved.
     */
    protected function markJobAsReserved(DatabaseJobRecord $job): DatabaseJobRecord
    {
        $this->getDatabase()->table($this->table)->where('id', $job->id)->update([
            'reserved_at' => $job->touch(),
            'attempts' => $job->increment(),
        ]);

        return $job;
    }

    /**
     * Determine whether the exception matches this job's reservation update.
     *
     * Override this alongside markJobAsReserved when changing its SQL or bindings.
     */
    protected function causedByReservationQuery(
        QueryException $exception,
        ConnectionInterface $database,
        DatabaseJobRecord $jobRecord
    ): bool {
        if ($exception->getConnectionName() !== $database->getNameWithReadWriteType()) {
            return false;
        }

        $query = $database->table($this->table)->where('id', $jobRecord->id);
        $values = ['reserved_at' => $jobRecord->reserved_at, 'attempts' => $jobRecord->attempts];
        $grammar = $query->getGrammar();

        return $exception->getSql() === $grammar->compileUpdate($query, $values)
            && $exception->getBindings() === $database->prepareBindings($query->cleanBindings(
                $grammar->prepareBindingsForUpdate($query->getRawBindings(), $values)
            ));
    }

    /**
     * Delete a reserved job from the queue.
     *
     * @throws Throwable
     */
    public function deleteReserved(string $queue, DatabaseJob $job): bool
    {
        return $this->removeReservation($queue, $job, null);
    }

    /**
     * Delete a reserved job from the reserved queue and release it.
     */
    public function deleteAndRelease(string $queue, DatabaseJob $job, int $delay): bool
    {
        return $this->removeReservation($queue, $job, $delay);
    }

    private function removeReservation(string $queue, DatabaseJob $job, ?int $delay): bool
    {
        return $this->getDatabase()->transaction(function () use ($queue, $job, $delay): bool {
            if (! $this->lockReservation($job)) {
                return false;
            }

            $this->getDatabase()->table($this->table)->where('id', $job->getJobId())->delete();
            if ($delay !== null) {
                $this->release($queue, $job->getJobRecord(), $delay);
            }

            return true;
        });
    }

    /**
     * Lock the job's row and determine whether the job still holds its reservation.
     *
     * A job that runs past "retry_after" is reserved again by another worker. The first
     * worker must then leave the row alone: deleting it would drop the newer reservation,
     * and releasing it would bring back a job the other worker may already have finished.
     */
    protected function lockReservation(DatabaseJob $job): bool
    {
        $row = $this->getDatabase()->table($this->table)->lockForUpdate()->find($job->getJobId());

        if ($row === null) {
            return false;
        }

        $record = $job->getJobRecord();

        // Drivers differ on whether integers are returned as strings.
        return (int) $row->attempts === (int) $record->attempts
            && (string) $row->reserved_at === (string) $record->reserved_at;
    }

    /**
     * Delete all of the jobs from the queue.
     */
    public function clear(UnitEnum|string|null $queue = null): int
    {
        return $this->getDatabase()->table($this->table)
            ->where('queue', $this->getQueue($queue))
            ->delete();
    }

    /**
     * Get the queue or return the default.
     */
    public function getQueue(UnitEnum|string|null $queue): string
    {
        $queue = $this->normalizeQueue($queue);

        return $this->resolveQueue($queue === null || $queue === '' ? $this->default : $queue);
    }

    /**
     * Refuse a failover attempt whose insert could still roll back after the batch has committed.
     */
    private function ensureForwardedBatchCanBeStored(object|string $job): void
    {
        if (! isset($job->batchId)) {
            return;
        }

        $forwarded = CoroutineContext::get(self::OUTBOX_FORWARDED_CONTEXT_KEY);
        if (($forwarded['job'] ?? null) === $job && isset($forwarded['onFailure']) && $forwarded['afterCommitHandled']) {
            $connection = $this->getDatabase();
            if ($connection->hasApplicableTransaction()) {
                $this->reportForwardedFailure($job, false);
                throw new LogicException("Cannot deliver a batched job through failover while queue database [{$connection->getNameWithReadWriteType()}] has an open transaction.");
            }
        }
    }

    /**
     * Keep writes on a separate delivery connection outside its caller's transaction.
     */
    public function ensureBatchCanBeEnqueued(array $jobs, string $connection, bool $ownerHasTransaction): void
    {
        $delivery = $this->getDatabase();
        if ($delivery->getNameWithReadWriteType() === $connection || ! $delivery->hasApplicableTransaction()) {
            parent::ensureBatchCanBeEnqueued($jobs, $connection, $ownerHasTransaction);
            return;
        }

        $customBulk = $this->usesCustomBatchDelivery();
        if (array_any($jobs, fn ($job) => $customBulk || ! $this->shouldStageViaOutbox($job))) {
            throw new LogicException("Dispatch after the transaction on the queue database [{$delivery->getNameWithReadWriteType()}] commits, or use the batch database [{$connection}].");
        }
    }

    /**
     * A jobs insert participates in enrollment only on its own connection.
     */
    protected function batchWaitsForOwner(string $connection): bool
    {
        return $this->getDatabase()->getNameWithReadWriteType() !== $connection;
    }

    /**
     * Avoid a second durable table when the jobs insert already belongs to its owner.
     */
    protected function shouldStageViaOutbox(object|string $job): bool
    {
        if (! $this->shouldDispatchViaOutbox($job) || ! $this->container->bound('db.transactions')) {
            return false;
        }

        /** @var DatabaseTransactionsManager $transactions */
        $transactions = $this->container->make('db.transactions');
        $active = [];

        foreach ($transactions->callbackApplicableTransactions() as $transaction) {
            $active[$transaction->connection] = true;
        }

        if ($active === []) {
            return false;
        }

        $target = $this->getDatabase()->getNameWithReadWriteType() ?? '';
        $explicit = $job->outboxDatabase ?? null;

        return ! (isset($active[$target]) && ($explicit === null
            ? count($active) === 1
            : $this->resolver->connection($explicit)->getNameWithReadWriteType() === $target));
    }

    /**
     * Keep an already-atomic outbox-selected insert inside its transaction.
     */
    protected function shouldDispatchAfterCommit(object|string $job): bool
    {
        return ! $this->shouldDispatchViaOutbox($job) && parent::shouldDispatchAfterCommit($job);
    }

    /**
     * Capture the logical destination before publication-time forwarding.
     */
    protected function resolveOutboxQueue(?string $queue): ?string
    {
        return $queue === null || $queue === '' ? $this->default : $queue;
    }

    /**
     * Publish delayed database jobs immediately with their future availability.
     */
    protected function availableAtForOutbox(?string $queue, ?int $deliverAt): int
    {
        return $this->currentTime();
    }

    /**
     * Get the underlying database connection.
     */
    public function getDatabase(): Connection
    {
        return $this->resolver->connection(
            $this->connection ?? ConnectionName::requireWritable($this->resolver->getDefaultConnection())
        );
    }
}
