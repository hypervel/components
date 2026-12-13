<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Bus;

use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Bus\ChainDefaults;
use Hypervel\Bus\ChainedBatch;
use Hypervel\Container\Container;
use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Queue\Attributes\Connection;
use Hypervel\Queue\Attributes\Delay;
use Hypervel\Queue\Attributes\Queue as QueueAttribute;
use Hypervel\Queue\CallQueuedClosure;
use Hypervel\Support\Collection;
use Hypervel\Support\Traits\Conditionable;
use Laravel\SerializableClosure\SerializableClosure;
use UnitEnum;

use function array_push;
use function array_unshift;
use function Hypervel\Support\enum_value;
use function is_string;
use function value;

class PendingChain
{
    use Conditionable;

    /**
     * The name of the connection the chain should be sent to.
     */
    public ?string $connection = null;

    /**
     * The name of the queue the chain should be sent to.
     */
    public ?string $queue = null;

    /**
     * The number of seconds before the chain should be made available.
     */
    public DateInterval|DateTimeInterface|int|null $delay = null;

    /**
     * The callbacks to be executed on failure.
     *
     * @var array<int, callable|SerializableClosure>
     */
    public array $catchCallbacks = [];

    /**
     * Create a new PendingChain instance.
     *
     * @param mixed $job the class name of the job being dispatched
     * @param array<array-key, null|array<array-key, mixed>|object> $chain the jobs to be chained
     */
    public function __construct(
        public mixed $job,
        public array $chain
    ) {
    }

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
     * Prepend a job to the chain.
     *
     * @return $this
     */
    public function prepend(mixed $job): static
    {
        $jobs = ChainedBatch::prepareNestedBatches(
            Collection::wrap($job)
        );

        if ($this->job) {
            array_unshift($this->chain, $this->job);
        }

        $this->job = $jobs->shift();

        array_unshift($this->chain, ...$jobs->toArray());

        return $this;
    }

    /**
     * Append a job to the chain.
     *
     * @return $this
     */
    public function append(mixed $job): static
    {
        $jobs = ChainedBatch::prepareNestedBatches(
            Collection::wrap($job)
        );

        if (! $this->job) {
            $this->job = $jobs->shift();
        }

        array_push($this->chain, ...$jobs->toArray());

        return $this;
    }

    /**
     * Set the desired delay in seconds for the chain.
     *
     * @return $this
     */
    public function delay(DateInterval|DateTimeInterface|int|null $delay): static
    {
        $this->delay = $delay;

        return $this;
    }

    /**
     * Add a callback to be executed on job failure.
     *
     * @return $this
     */
    public function catch(callable $callback): static
    {
        $this->catchCallbacks[] = $callback instanceof Closure
            ? new SerializableClosure($callback)
            : $callback;

        return $this;
    }

    /**
     * Get the "catch" callbacks that have been registered.
     *
     * @return array<int, callable|SerializableClosure>
     */
    public function catchCallbacks(): array
    {
        return $this->catchCallbacks;
    }

    /**
     * Dispatch the job chain.
     */
    public function dispatch(mixed ...$arguments): mixed
    {
        return Container::getInstance()
            ->make(Dispatcher::class)
            ->dispatch($this->prepareFirstJob($arguments));
    }

    /**
     * Prepare the first job of the chain for dispatch.
     *
     * @param array<array-key, mixed> $arguments
     */
    protected function prepareFirstJob(array $arguments): object
    {
        if (is_string($this->job)) {
            $firstJob = new $this->job(...$arguments);
        } elseif ($this->job instanceof Closure) {
            $firstJob = CallQueuedClosure::create($this->job);
        } else {
            $firstJob = $this->job;
        }

        // Laravel checks only the job's properties, so a chain default replaced the job's own
        // #[Connection], #[Queue] or #[Delay]. The job's own attribute or property beats the chain default.
        $defaults = new ChainDefaults;

        if ($this->connection !== null && $this->connection !== '') {
            $firstJob->chainConnection = $this->connection;

            if ($defaults->appliesTo($firstJob, Connection::class, 'connection')) {
                $firstJob->connection = $this->connection;
            }
        }

        if ($this->queue !== null && $this->queue !== '') {
            $firstJob->chainQueue = $this->queue;

            if ($defaults->appliesTo($firstJob, QueueAttribute::class, 'queue')) {
                $firstJob->queue = $this->queue;
            }
        }

        if ($this->delay && $defaults->appliesTo($firstJob, Delay::class, 'delay')) {
            $firstJob->delay = $this->delay;
        }

        $firstJob->chain($this->chain);
        $firstJob->chainCatchCallbacks = $this->catchCallbacks();

        return $firstJob;
    }

    /**
     * Dispatch the job chain if the given truth test passes.
     */
    public function dispatchIf(bool|Closure $boolean): mixed
    {
        return value($boolean) ? $this->dispatch() : null;
    }

    /**
     * Dispatch the job chain unless the given truth test passes.
     */
    public function dispatchUnless(bool|Closure $boolean): mixed
    {
        return ! value($boolean) ? $this->dispatch() : null;
    }
}
