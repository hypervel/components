<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\ObjectPool\Factory;
use Hypervel\Contracts\Queue\IndexAwareQueue;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Contracts\Queue\PublishesOutboxMessages;
use Hypervel\Contracts\Queue\Queue as QueueContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\ObjectPool\Lease;
use Hypervel\ObjectPool\PoolDefinition;
use Hypervel\ObjectPool\PoolErrorReporter;
use Hypervel\ObjectPool\PoolProxy;
use Hypervel\Queue\Jobs\Job as PoolLeaseAwareJob;
use Hypervel\Queue\Outbox\Concerns\PublishesOutboxMessagesSequentially;
use Hypervel\Queue\Outbox\OutboxBatchResult;
use Hypervel\Queue\Outbox\OutboxMessage;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Collection;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;
use UnitEnum;

use function array_keys;
use function func_get_args;

class QueuePoolProxy extends PoolProxy implements QueueContract, EnqueuesBatchJobs, IndexAwareQueue, PublishesOutboxMessages
{
    use PublishesOutboxMessagesSequentially;

    /**
     * The logical connection name applied to each borrowed queue.
     */
    protected string $connectionName = '';

    /** @var Closure(Closure(Queue): mixed): mixed */
    protected Closure $afterCommitDispatcher;

    /**
     * Create a pooled queue proxy.
     */
    public function __construct(
        PoolDefinition $definition,
        Closure $createCallback,
        Factory $pools,
        ?Closure $releaseCallback = null,
    ) {
        $this->afterCommitDispatcher = $this->usingConnection(...);

        parent::__construct(
            $definition,
            $createCallback,
            $pools,
            static function (Queue $queue) use ($releaseCallback): void {
                $queue->setAfterCommitDispatcher(null);
                $releaseCallback?->__invoke($queue);
            },
        );
    }

    /**
     * Get the size of the queue.
     */
    public function size(UnitEnum|string|null $queue = null): int
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Get the number of pending jobs.
     */
    public function pendingSize(UnitEnum|string|null $queue = null): int
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Get the number of delayed jobs.
     */
    public function delayedSize(UnitEnum|string|null $queue = null): int
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Get the number of reserved jobs.
     */
    public function reservedSize(UnitEnum|string|null $queue = null): int
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Get the number of jobs across every queue.
     */
    public function totalSize(): int
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Get the number of pending jobs across every queue.
     */
    public function totalPendingSize(): int
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Get the number of delayed jobs across every queue.
     */
    public function totalDelayedSize(): int
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Get the number of reserved jobs across every queue.
     */
    public function totalReservedSize(): int
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Get the pending jobs for the given queue.
     */
    public function pendingJobs(UnitEnum|string|null $queue = null): Collection
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Get the delayed jobs for the given queue.
     */
    public function delayedJobs(UnitEnum|string|null $queue = null): Collection
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Get the reserved jobs for the given queue.
     */
    public function reservedJobs(UnitEnum|string|null $queue = null): Collection
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Get all pending jobs across every queue.
     */
    public function allPendingJobs(): Collection
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Get all delayed jobs across every queue.
     */
    public function allDelayedJobs(): Collection
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Get all reserved jobs across every queue.
     */
    public function allReservedJobs(): Collection
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Get the creation timestamp of the oldest pending job, excluding delayed jobs.
     */
    public function creationTimeOfOldestPendingJob(UnitEnum|string|null $queue = null): ?int
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Push a new job onto the queue.
     */
    public function push(object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Push a new job onto the queue.
     */
    public function pushOn(UnitEnum|string|null $queue, object|string $job, mixed $data = ''): mixed
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Push a raw payload onto the queue.
     */
    public function pushRaw(string $payload, UnitEnum|string|null $queue = null, array $options = []): mixed
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Push a new job onto the queue after (n) seconds.
     */
    public function later(DateInterval|DateTimeInterface|int $delay, object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Push a new job onto a specific queue after (n) seconds.
     */
    public function laterOn(UnitEnum|string|null $queue, DateInterval|DateTimeInterface|int $delay, object|string $job, mixed $data = ''): mixed
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Push an array of jobs onto the queue.
     */
    public function bulk(array $jobs, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        return $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Check the borrowed transport's transaction requirements before enrolling a batch.
     *
     * @internal
     */
    public function ensureBatchCanBeEnqueued(array $jobs, string $connection, bool $ownerHasTransaction): void
    {
        $this->invoke(__FUNCTION__, func_get_args());
    }

    /**
     * Enqueue through one lease and preserve its result if releasing the lease fails.
     *
     * @internal
     */
    public function bulkForBatch(
        array $jobs,
        Closure $onDeferredRejection,
        mixed $data = '',
        UnitEnum|string|null $queue = null,
        ?string $batchTransactionConnection = null,
    ): BatchEnqueueResult {
        $result = null;
        try {
            return $this->usingConnection(static function (Queue $owner) use ($jobs, $onDeferredRejection, $data, $queue, $batchTransactionConnection, &$result) {
                return $result = $owner->bulkForBatch($jobs, $onDeferredRejection, $data, $queue, $batchTransactionConnection);
            });
        } catch (Throwable $failure) {
            if ($result === null) {
                return BatchEnqueueResult::failed($failure, $jobs);
            }

            if ($result->failure === null) {
                return new BatchEnqueueResult($failure, array_keys($jobs));
            }

            return new BatchEnqueueResult(
                Coroutine::preferCancellation($result->failure, $failure),
                $result->accepted,
                $result->unknown,
                $result->rejected,
            );
        }
    }

    /**
     * Publish a stored batch while borrowing its transport only once.
     *
     * @param list<OutboxMessage> $messages
     */
    public function publishOutboxMessages(array $messages): OutboxBatchResult
    {
        return $this->usingConnection(fn (QueueContract $queue): OutboxBatchResult => $queue instanceof PublishesOutboxMessages
            ? $queue->publishOutboxMessages($messages)
            : $this->publishOutboxMessagesSequentially($queue, $messages));
    }

    /**
     * Run a callback with the underlying SQS queue.
     *
     * @template T
     *
     * @param Closure(SqsQueue): T $callback
     * @return T
     */
    public function withConnection(Closure $callback): mixed
    {
        if ($this->definition->resourceType !== 'sqs') {
            throw new RuntimeException('Direct queue connection access is only supported for SQS queues.');
        }

        return $this->usingConnection(static function (Queue $queue) use ($callback) {
            /** @var SqsQueue $queue */
            return $callback($queue);
        });
    }

    /**
     * Run a callback with a borrowed queue instance.
     *
     * Unlike withConnection(), this lends any pooled queue, for framework code
     * that must inspect the borrowed queue itself.
     *
     * @template T
     *
     * @param Closure(Queue&QueueContract): T $callback
     * @return T
     *
     * @internal
     */
    public function withBorrowedQueue(Closure $callback): mixed
    {
        return $this->usingConnection($callback);
    }

    /**
     * Pop the next job off of the queue.
     */
    public function pop(UnitEnum|string|null $queue = null, int $index = 0): ?Job
    {
        $lease = $this->lease();

        try {
            /** @var QueueContract $connection */
            $connection = $lease->get();
            $job = $connection instanceof IndexAwareQueue
                ? $connection->pop($queue, $index)
                : $connection->pop($queue);

            if ($job === null) {
                $lease->release();

                return null;
            }

            if (! $job instanceof PoolLeaseAwareJob) {
                try {
                    $job->release(0);
                } catch (CanceledException $requeueCancellation) {
                    $lease->discardAfterFailure($requeueCancellation);
                } catch (Throwable $requeueException) {
                    $lease->discardAfterFailure(new RuntimeException(
                        'Pooled queue connections require jobs extending Hypervel\Queue\Jobs\Job; '
                        . 'requeueing the popped job also failed.',
                        previous: $requeueException,
                    ));
                }

                throw new RuntimeException(
                    'Pooled queue connections require jobs extending Hypervel\Queue\Jobs\Job.'
                );
            }

            try {
                return $job->withPoolLease($lease);
            } catch (Throwable $attachmentException) {
                if (Coroutine::causedByCancellation($attachmentException)) {
                    $lease->discardAfterFailure($attachmentException);
                }

                try {
                    $job->release(0);
                } catch (Throwable $recoveryException) {
                    if (Coroutine::causedByCancellation($recoveryException)) {
                        $lease->discardAfterFailure($recoveryException);
                    }

                    PoolErrorReporter::report($recoveryException);

                    $lease->discardAfterFailure($attachmentException);
                }

                throw $attachmentException;
            }
        } catch (Throwable $operationException) {
            // Inner recovery can finalize this lease before throwing here.
            $lease->releaseAfterFailure($operationException);
        }
    }

    /**
     * Get the connection name for the queue.
     */
    public function getConnectionName(): string
    {
        return $this->connectionName;
    }

    /**
     * Set the connection name for the queue.
     *
     * Queue connection proxies are cached on QueueManager; runtime use races
     * across coroutines and changes every concurrent dispatch through this
     * connection.
     *
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function setConnectionName(string $name): static
    {
        $this->connectionName = $name;

        return $this;
    }

    /**
     * Return idle database sessions before waiting for a queue connection.
     */
    protected function lease(): Lease
    {
        ConnectionResolver::releaseIdleConnections();

        return parent::lease();
    }

    /**
     * Apply the proxy's logical connection name to a borrowed queue.
     */
    protected function configureBorrowed(object $object): void
    {
        /** @var Queue $object */
        $object->setConnectionName($this->connectionName);
        $object->setAfterCommitDispatcher($this->afterCommitDispatcher);
    }

    /**
     * Run a callback with a borrowed queue.
     *
     * @template T
     *
     * @param Closure(Queue&QueueContract): T $callback
     * @return T
     */
    protected function usingConnection(Closure $callback): mixed
    {
        $lease = $this->lease();

        try {
            /** @var Queue&QueueContract $queue */
            $queue = $lease->get();
            $result = $callback($queue);
        } catch (Throwable $operationException) {
            $lease->releaseAfterFailure($operationException);
        }

        $lease->release();

        return $result;
    }
}
