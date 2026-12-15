<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Bus;

use DateInterval;
use DateTimeInterface;
use Hypervel\Bus\DebounceLock;
use Hypervel\Bus\DispatchLockContext;
use Hypervel\Bus\UniqueLock;
use Hypervel\Container\Container;
use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcher;
use Hypervel\Contracts\Queue\PreparesForDispatch;
use Hypervel\Contracts\Queue\ShouldBeUnique;
use Hypervel\Queue\Attributes\DebounceFor;
use Hypervel\Queue\Attributes\ReadsQueueAttributes;
use Hypervel\Queue\Events\UniqueJobSkipped;
use Hypervel\Support\Traits\Conditionable;
use Laravel\SerializableClosure\SerializableClosure;
use LogicException;
use UnitEnum;

use function is_null;

class PendingDispatch
{
    use Conditionable;
    use ReadsQueueAttributes;

    /**
     * Indicates if the job should be dispatched immediately after sending the response.
     */
    protected bool $afterResponse = false;

    /**
     * Create a new pending job dispatch.
     */
    public function __construct(
        protected mixed $job
    ) {
    }

    /**
     * Set the desired connection for the job.
     *
     * @return $this
     */
    public function onConnection(UnitEnum|string|null $connection): static
    {
        $this->job->onConnection($connection);

        return $this;
    }

    /**
     * Set the desired queue for the job.
     *
     * @return $this
     */
    public function onQueue(UnitEnum|string|null $queue): static
    {
        $this->job->onQueue($queue);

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
        if (! is_null($group)) {
            $this->job->onGroup($group);
        }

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
        $this->job->withDeduplicator($deduplicator);

        return $this;
    }

    /**
     * Set the desired connection for the chain.
     *
     * @return $this
     */
    public function allOnConnection(UnitEnum|string|null $connection): static
    {
        $this->job->allOnConnection($connection);

        return $this;
    }

    /**
     * Set the desired queue for the chain.
     *
     * @return $this
     */
    public function allOnQueue(UnitEnum|string|null $queue): static
    {
        $this->job->allOnQueue($queue);

        return $this;
    }

    /**
     * Set the desired delay in seconds for the job.
     *
     * @return $this
     */
    public function delay(DateInterval|DateTimeInterface|int|null $delay): static
    {
        $this->job->delay($delay);

        return $this;
    }

    /**
     * Set the delay for the job to zero seconds.
     *
     * @return $this
     */
    public function withoutDelay(): static
    {
        $this->job->withoutDelay();

        return $this;
    }

    /**
     * Indicate that the job should be dispatched after the open parent database transactions have committed.
     *
     * @return $this
     */
    public function afterCommit(): static
    {
        $this->job->afterCommit();

        return $this;
    }

    /**
     * Indicate that the job should not wait until database transactions have been committed before dispatching.
     *
     * @return $this
     */
    public function beforeCommit(): static
    {
        $this->job->beforeCommit();

        return $this;
    }

    /**
     * Dispatch the job through the transactional outbox.
     *
     * @return $this
     */
    public function viaOutbox(): static
    {
        $this->job->viaOutbox();

        return $this;
    }

    /**
     * Dispatch the job without the transactional outbox.
     *
     * @return $this
     */
    public function withoutOutbox(): static
    {
        $this->job->withoutOutbox();

        return $this;
    }

    /**
     * Stage the job on the given database connection.
     *
     * @return $this
     */
    public function onOutboxDatabase(UnitEnum|string $connection): static
    {
        $this->job->onOutboxDatabase($connection);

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
        $this->job->chain($chain);

        return $this;
    }

    /**
     * Indicate that the job should be dispatched after the response is sent to the browser.
     *
     * @return $this
     */
    public function afterResponse(bool $afterResponse = true): static
    {
        $this->afterResponse = $afterResponse;

        return $this;
    }

    /**
     * Get the underlying job instance.
     */
    public function getJob(): mixed
    {
        return $this->job;
    }

    /**
     * Determine if the job should be dispatched.
     */
    protected function shouldDispatch(): bool
    {
        if ($this->job instanceof PreparesForDispatch && $this->job->prepareForDispatch() === false) {
            return false;
        }

        if (! $this->job instanceof ShouldBeUnique) {
            return true;
        }

        if ($this->getAttributeValue($this->job, DebounceFor::class, 'debounceFor') !== null) {
            throw new LogicException('A debounced job cannot also implement ShouldBeUnique.');
        }

        $container = Container::getInstance();
        $lockAcquired = (new UniqueLock($container->make(Cache::class), $this->afterResponse ? 'sync' : null))
            ->acquireForDispatch($this->job);

        if ($lockAcquired) {
            return true;
        }

        if ($container->bound('events')) {
            /** @var EventDispatcher $events */
            $events = $container->make('events');

            if ($events->hasListeners(UniqueJobSkipped::class)) {
                $events->dispatch(new UniqueJobSkipped($this->job));
            }
        }

        return false;
    }

    /**
     * Acquire a debounce lock for the job and set its delay.
     *
     * @throws LogicException
     */
    protected function acquireDebounceLock(): void
    {
        /** @var ?int $debounceFor */
        $debounceFor = $this->getAttributeValue($this->job, DebounceFor::class, 'debounceFor');

        if ($debounceFor === null) {
            return;
        }

        $result = (new DebounceLock(Container::getInstance()->make(Cache::class), $this->afterResponse ? 'sync' : null))
            ->acquireForDispatch($this->job, $debounceFor);

        if (is_null($this->job->delay)) {
            $this->job->delay = $result['maxWaitExceeded'] ? 0 : $debounceFor;
        }
    }

    /**
     * Dynamically proxy methods to the underlying job.
     *
     * @param array<array-key, mixed> $parameters
     * @return $this
     */
    public function __call(string $method, array $parameters): static
    {
        $this->job->{$method}(...$parameters);

        return $this;
    }

    /**
     * Handle the object's destruction.
     */
    public function __destruct()
    {
        try {
            if (! $this->shouldDispatch()) {
                return;
            }

            $this->acquireDebounceLock();

            if ($this->afterResponse) {
                Container::getInstance()
                    ->make(Dispatcher::class)
                    ->dispatchAfterResponse($this->job);
            } else {
                Container::getInstance()
                    ->make(Dispatcher::class)
                    ->dispatch($this->job);
            }
        } finally {
            DispatchLockContext::release($this->job);
        }
    }
}
