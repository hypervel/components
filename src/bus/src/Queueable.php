<?php

declare(strict_types=1);

namespace Hypervel\Bus;

use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Queue\Attributes\Connection;
use Hypervel\Queue\Attributes\Queue as QueueAttribute;
use Hypervel\Queue\CallQueuedClosure;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Laravel\SerializableClosure\SerializableClosure;
use PHPUnit\Framework\Assert as PHPUnit;
use RuntimeException;
use Throwable;
use UnitEnum;

use function array_all;
use function array_keys;
use function array_map;
use function array_merge;
use function array_shift;
use function class_exists;
use function get_class;
use function Hypervel\Support\enum_value;
use function is_array;
use function is_object;
use function serialize;
use function unserialize;

trait Queueable
{
    use InteractsWithQueueOutbox;

    /**
     * The name of the connection the job should be sent to.
     */
    public ?string $connection = null;

    /**
     * The name of the queue the job should be sent to.
     */
    public ?string $queue = null;

    /**
     * The message group the job should be sent to.
     *
     * This feature is only supported by some queues, such as Amazon SQS.
     *
     * @var null|array<string, null|int|string|UnitEnum>|int|string
     */
    public array|string|int|null $messageGroup = null;

    /**
     * The deduplicator callback the job should use to generate the deduplication ID.
     *
     * This feature is only supported by some queues, such as Amazon SQS FIFO.
     *
     * @var null|array<string, null|callable|SerializableClosure>|callable|SerializableClosure
     */
    public mixed $deduplicator = null;

    /**
     * The lock owner token for debounce supersession checks.
     */
    public string $debounceOwner = '';

    /**
     * The owner of the unique job lock.
     */
    public string $uniqueLockOwner = '';

    /**
     * The number of seconds before the job should be made available.
     *
     * @var null|array<string, null|DateInterval|DateTimeInterface|int>|DateInterval|DateTimeInterface|int
     */
    public array|DateInterval|DateTimeInterface|int|null $delay = null;

    /**
     * Indicates whether the job should be dispatched after the open parent database transactions have committed.
     */
    public ?bool $afterCommit = null;

    /**
     * The middleware the job should be dispatched through.
     *
     * @var array<int, callable|object|string>
     */
    public array $middleware = [];

    /**
     * The jobs that should run if this job is successful.
     *
     * @var array<int, string>
     */
    public array $chained = [];

    /**
     * The name of the connection the chain should be sent to.
     */
    public ?string $chainConnection = null;

    /**
     * The name of the queue the chain should be sent to.
     */
    public ?string $chainQueue = null;

    /**
     * The callbacks to be executed on chain failure.
     *
     * @var null|array<int, callable|SerializableClosure>
     */
    public ?array $chainCatchCallbacks = null;

    /**
     * Set the desired connection for the job.
     *
     * @return $this
     */
    public function onConnection(UnitEnum|string|null $connection): static
    {
        $this->connection = $connection instanceof UnitEnum
            ? (string) enum_value($connection)
            : $connection;

        return $this;
    }

    /**
     * Set the desired queue for the job.
     *
     * @return $this
     */
    public function onQueue(UnitEnum|string|null $queue): static
    {
        $this->queue = $queue instanceof UnitEnum
            ? (string) enum_value($queue)
            : $queue;

        return $this;
    }

    /**
     * Set the desired job message group.
     *
     * This feature is only supported by some queues, such as Amazon SQS.
     *
     * @param null|array<string, null|int|string|UnitEnum>|int|string|UnitEnum $group
     * @return $this
     */
    public function onGroup(array|UnitEnum|string|int|null $group): static
    {
        $this->messageGroup = enum_value($group);

        return $this;
    }

    /**
     * Set the desired job deduplicator callback.
     *
     * This feature is only supported by some queues, such as Amazon SQS FIFO.
     *
     * @param null|array<string, null|callable|SerializableClosure>|callable $deduplicator
     * @return $this
     */
    public function withDeduplicator(array|callable|null $deduplicator): static
    {
        $this->deduplicator = match (true) { // @phpstan-ignore assign.propertyType (Wrapping closures preserves callable pairs and channel keys.)
            $deduplicator instanceof Closure => new SerializableClosure($deduplicator),
            // Notifications may pass callbacks keyed by channel; keep them serializable.
            is_array($deduplicator) => array_map(
                static fn (mixed $callback): mixed => $callback instanceof Closure ? new SerializableClosure($callback) : $callback,
                $deduplicator,
            ),
            default => $deduplicator,
        };

        return $this;
    }

    /**
     * Set the desired connection for the chain.
     *
     * @return $this
     */
    public function allOnConnection(UnitEnum|string|null $connection): static
    {
        $resolvedConnection = $connection instanceof UnitEnum
            ? (string) enum_value($connection)
            : $connection;

        $this->chainConnection = $resolvedConnection;
        $this->connection = $resolvedConnection;

        return $this;
    }

    /**
     * Set the desired queue for the chain.
     *
     * @return $this
     */
    public function allOnQueue(UnitEnum|string|null $queue): static
    {
        $resolvedQueue = $queue instanceof UnitEnum
            ? (string) enum_value($queue)
            : $queue;

        $this->chainQueue = $resolvedQueue;
        $this->queue = $resolvedQueue;

        return $this;
    }

    /**
     * Set the desired delay in seconds for the job.
     *
     * @param null|array<string, null|DateInterval|DateTimeInterface|int>|DateInterval|DateTimeInterface|int $delay
     * @return $this
     */
    public function delay(array|DateInterval|DateTimeInterface|int|null $delay): static
    {
        $this->delay = $delay;

        return $this;
    }

    /**
     * Set the delay for the job to zero seconds.
     *
     * @return $this
     */
    public function withoutDelay(): static
    {
        $this->delay = 0;

        return $this;
    }

    /**
     * Indicate that the job should be dispatched after the open parent database transactions have committed.
     *
     * @return $this
     */
    public function afterCommit(): static
    {
        $this->afterCommit = true;

        return $this;
    }

    /**
     * Indicate that the job should not wait until database transactions have been committed before dispatching.
     *
     * @return $this
     */
    public function beforeCommit(): static
    {
        $this->afterCommit = false;

        return $this;
    }

    /**
     * Specify the middleware the job should be dispatched through.
     *
     * @param array<int, callable|object|string>|object $middleware
     * @return $this
     */
    public function through(array|object $middleware): static
    {
        $this->middleware = Arr::wrap($middleware);

        return $this;
    }

    /**
     * Set the jobs that should run if this job is successful.
     *
     * @param array<array-key, null|array<array-key, mixed>|object> $chain
     * @return $this
     */
    public function chain(array $chain): static
    {
        $this->chained = ChainedBatch::prepareNestedBatches(new Collection($chain))
            ->map(fn ($job) => $this->serializeJob($job))
            ->all();

        return $this;
    }

    /**
     * Prepend a job to the current chain so that it is run after the currently running job.
     *
     * @return $this
     */
    public function prependToChain(mixed $job): static
    {
        $jobs = ChainedBatch::prepareNestedBatches(Collection::wrap($job));

        foreach ($jobs->reverse() as $job) {
            $this->chained = Arr::prepend($this->chained, $this->serializeJob($job));
        }

        return $this;
    }

    /**
     * Append a job to the end of the current chain.
     *
     * @return $this
     */
    public function appendToChain(mixed $job): static
    {
        $jobs = ChainedBatch::prepareNestedBatches(Collection::wrap($job));

        foreach ($jobs as $job) {
            $this->chained = array_merge($this->chained, [$this->serializeJob($job)]);
        }

        return $this;
    }

    /**
     * Serialize a job for queuing.
     *
     * @throws RuntimeException
     */
    protected function serializeJob(mixed $job): string
    {
        if ($job instanceof Closure) {
            if (! class_exists(CallQueuedClosure::class)) {
                throw new RuntimeException(
                    'To enable support for closure jobs, please install the hypervel/queue package.'
                );
            }

            $job = CallQueuedClosure::create($job);
        }

        return serialize($job);
    }

    /**
     * Dispatch the next job on the chain.
     */
    public function dispatchNextJobInChain(): void
    {
        if (! empty($this->chained)) {
            dispatch(tap(unserialize(array_shift($this->chained)), function ($next) {
                $next->chained = $this->chained;

                // Laravel checks only the job's properties, so a chain default replaced the job's own
                // #[Connection] or #[Queue]. The job's own attribute or property beats the chain default.
                $defaults = new ChainDefaults;

                $next->onConnection($defaults->appliesTo($next, Connection::class, 'connection')
                    ? $this->chainConnection
                    : $next->connection);
                $next->onQueue($defaults->appliesTo($next, QueueAttribute::class, 'queue')
                    ? $this->chainQueue
                    : $next->queue);

                $next->chainConnection = $this->chainConnection;
                $next->chainQueue = $this->chainQueue;
                $next->chainCatchCallbacks = $this->chainCatchCallbacks;
            }));
        }
    }

    /**
     * Invoke all of the chain's failed job callbacks.
     */
    public function invokeChainCatchCallbacks(?Throwable $e): void
    {
        (new Collection($this->chainCatchCallbacks))->each(function ($callback) use ($e) {
            $callback($e);
        });
    }

    /**
     * Assert that the job has the given chain of jobs attached to it.
     *
     * @param array<int, class-string|object> $expectedChain
     */
    public function assertHasChain(array $expectedChain): void
    {
        PHPUnit::assertTrue(
            (new Collection($expectedChain))->isNotEmpty(),
            'The expected chain can not be empty.'
        );

        if ((new Collection($expectedChain))->contains(fn ($job) => is_object($job))) {
            $matches = array_keys($expectedChain) === array_keys($this->chained)
                && array_all($expectedChain, fn ($job, $key) => Batch::matchesChainedJob($job, $this->chained[$key]));
        } else {
            $chain = (new Collection($this->chained))->map(fn ($job) => get_class(unserialize($job)))->all();
            $matches = $expectedChain === $chain;
        }

        PHPUnit::assertTrue(
            $matches,
            'The job does not have the expected chain.'
        );
    }

    /**
     * Assert that the job has no remaining chained jobs.
     */
    public function assertDoesntHaveChain(): void
    {
        PHPUnit::assertEmpty($this->chained, 'The job has chained jobs.');
    }
}
