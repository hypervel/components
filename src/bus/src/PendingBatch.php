<?php

declare(strict_types=1);

namespace Hypervel\Bus;

use Closure;
use Hypervel\Bus\Events\BatchDispatched;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\Traits\Conditionable;
use InvalidArgumentException;
use Laravel\SerializableClosure\SerializableClosure;
use RuntimeException;
use Throwable;
use UnitEnum;

use function function_exists;
use function Hypervel\Support\enum_value;
use function is_array;
use function is_callable;
use function is_iterable;
use function sprintf;
use function value;

class PendingBatch
{
    use Conditionable;

    /**
     * The batch name.
     */
    public string $name = '';

    /**
     * The batch options.
     *
     * @var array<string, mixed>
     */
    public array $options = [];

    /**
     * Jobs that have been verified to contain the Batchable trait.
     *
     * @var array<class-string, bool>
     */
    protected static array $batchableClasses = [];

    /**
     * Create a new pending batch instance.
     *
     * @param Collection<array-key, mixed> $jobs
     */
    public function __construct(
        protected Container $container,
        public Collection $jobs,
    ) {
        $this->jobs = $jobs->filter()->values()->each(function (object|array $job) {
            $this->ensureJobIsBatchable($job);
        });
    }

    /**
     * Add jobs to the batch.
     *
     * @param iterable<mixed, mixed>|object $jobs
     * @return $this
     */
    public function add(iterable|object $jobs): static
    {
        $jobs = is_iterable($jobs) ? $jobs : Arr::wrap($jobs);

        foreach ($jobs as $job) {
            $this->ensureJobIsBatchable($job);

            $this->jobs->push($job);
        }

        return $this;
    }

    /**
     * Ensure the given job is batchable.
     *
     * @param array<array-key, mixed>|object $job
     * @throws RuntimeException
     */
    protected function ensureJobIsBatchable(object|array $job): void
    {
        foreach (Arr::wrap($job) as $job) {
            if ($job instanceof PendingBatch || $job instanceof Closure) {
                continue;
            }

            if (! (static::$batchableClasses[$job::class] ?? false) && ! isset(class_uses_recursive($job)[Batchable::class])) {
                static::$batchableClasses[$job::class] = false;

                throw new RuntimeException(sprintf('Attempted to batch job [%s], but it does not use the Batchable trait.', $job::class));
            }

            static::$batchableClasses[$job::class] = true;
        }
    }

    /**
     * Add a callback to be executed when the batch is stored.
     *
     * @return $this
     */
    public function before(callable $callback): static
    {
        $this->registerCallback('before', $callback);

        return $this;
    }

    /**
     * Get the "before" callbacks that have been registered with the pending batch.
     *
     * @return array<int, callable>
     */
    public function beforeCallbacks(): array
    {
        return $this->options['before'] ?? [];
    }

    /**
     * Add a callback to be executed after a job in the batch have executed successfully.
     *
     * @return $this
     */
    public function progress(callable $callback): static
    {
        $this->registerCallback('progress', $callback);

        return $this;
    }

    /**
     * Get the "progress" callbacks that have been registered with the pending batch.
     *
     * @return array<int, callable>
     */
    public function progressCallbacks(): array
    {
        return $this->options['progress'] ?? [];
    }

    /**
     * Add a callback to be executed after all jobs in the batch have executed successfully.
     *
     * @return $this
     */
    public function then(callable $callback): static
    {
        $this->registerCallback('then', $callback);

        return $this;
    }

    /**
     * Get the "then" callbacks that have been registered with the pending batch.
     *
     * @return array<int, callable>
     */
    public function thenCallbacks(): array
    {
        return $this->options['then'] ?? [];
    }

    /**
     * Add a callback to be executed after the first failing job in the batch.
     *
     * @return $this
     */
    public function catch(callable $callback): static
    {
        $this->registerCallback('catch', $callback);

        return $this;
    }

    /**
     * Get the "catch" callbacks that have been registered with the pending batch.
     *
     * @return array<int, callable>
     */
    public function catchCallbacks(): array
    {
        return $this->options['catch'] ?? [];
    }

    /**
     * Add a callback to be executed after the batch has finished executing.
     *
     * @return $this
     */
    public function finally(callable $callback): static
    {
        $this->registerCallback('finally', $callback);

        return $this;
    }

    /**
     * Get the "finally" callbacks that have been registered with the pending batch.
     *
     * @return array<int, callable>
     */
    public function finallyCallbacks(): array
    {
        return $this->options['finally'] ?? [];
    }

    /**
     * Indicate that the batch should not be canceled when a job within the batch fails.
     *
     * Optionally, add callbacks to be executed upon each job failure.
     *
     * @param array<array-key, callable(Batch, ?Throwable): mixed>|bool|(callable(Batch, ?Throwable): mixed) $param
     * @return $this
     */
    public function allowFailures(mixed $param = true): static
    {
        // Arr::wrap() would split a callable array into two entries.
        if (is_callable($param)) {
            $this->registerCallback('failure', $param);
        } elseif (is_array($param)) {
            foreach ($param as $callback) {
                if (is_callable($callback)) {
                    $this->registerCallback('failure', $callback);
                }
            }
        }

        $this->options['allowFailures'] = $param !== false;

        return $this;
    }

    /**
     * Determine if the pending batch allows jobs to fail without cancelling the batch.
     */
    public function allowsFailures(): bool
    {
        return Arr::get($this->options, 'allowFailures', false) === true;
    }

    /**
     * Get the "failure" callbacks that have been registered with the pending batch.
     *
     * @return array<int, callable>
     */
    public function failureCallbacks(): array
    {
        return $this->options['failure'] ?? [];
    }

    /**
     * Register a callback with proper serialization.
     */
    private function registerCallback(string $type, Closure|callable $callback): void
    {
        $this->options[$type][] = $callback instanceof Closure
            ? new SerializableClosure($callback)
            : $callback;
    }

    /**
     * Set the name for the batch.
     *
     * @return $this
     */
    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /**
     * Specify the queue connection that the batched jobs should run on.
     *
     * @return $this
     */
    public function onConnection(UnitEnum|string $connection): static
    {
        $this->options['connection'] = $connection instanceof UnitEnum
            ? (string) enum_value($connection)
            : $connection;

        return $this;
    }

    /**
     * Get the connection used by the pending batch.
     */
    public function connection(): ?string
    {
        return $this->options['connection'] ?? null;
    }

    /**
     * Specify the queue that the batched jobs should run on.
     *
     * @return $this
     */
    public function onQueue(UnitEnum|string|null $queue): static
    {
        $this->options['queue'] = $queue instanceof UnitEnum
            ? (string) enum_value($queue)
            : $queue;

        return $this;
    }

    /**
     * Get the queue used by the pending batch.
     */
    public function queue(): ?string
    {
        return $this->options['queue'] ?? null;
    }

    /**
     * Dispatch batched jobs through the transactional outbox by default.
     *
     * @return $this
     */
    public function viaOutbox(): static
    {
        $this->options['viaOutbox'] = true;

        return $this;
    }

    /**
     * Dispatch batched jobs without the transactional outbox by default.
     *
     * @return $this
     */
    public function withoutOutbox(): static
    {
        $this->options['viaOutbox'] = false;

        unset($this->options['outboxDatabase']);

        return $this;
    }

    /**
     * Stage batched jobs on the given database connection by default.
     *
     * @return $this
     */
    public function onOutboxDatabase(UnitEnum|string $connection): static
    {
        $connection = (string) enum_value($connection);

        if ($connection === '') {
            throw new InvalidArgumentException('The outbox database connection must not be empty.');
        }

        $this->options['outboxDatabase'] = $connection;
        $this->options['viaOutbox'] = true;

        return $this;
    }

    /**
     * Add additional data into the batch's options array.
     *
     * @return $this
     */
    public function withOption(string $key, mixed $value): static
    {
        $this->options[$key] = $value;

        return $this;
    }

    /**
     * Dispatch the batch.
     *
     * @throws Throwable
     */
    public function dispatch(): Batch
    {
        $repository = $this->container->make(BatchRepository::class);

        try {
            $batch = $this->store($repository);

            $added = $batch->add($this->jobs);
        } catch (Throwable $e) {
            // Keep the original failure in flight so cleanup errors retain its cancellation chain.
            try {
                throw $e;
            } finally {
                if (isset($batch)) {
                    $this->deleteIfEmpty($batch, $repository);
                }
            }
        }

        if ($added === null) {
            return $batch;
        }

        $events = $this->container->make(EventDispatcher::class);

        if ($events->hasListeners(BatchDispatched::class)) {
            if ($added->loadMissingJobCounts() === null) {
                return $batch;
            }
            $events->dispatch(new BatchDispatched($added));
        }

        return $added;
    }

    /**
     * Dispatch the batch after the response is sent to the browser.
     */
    public function dispatchAfterResponse(): Batch
    {
        $repository = $this->container->make(BatchRepository::class);

        $batch = $this->store($repository);

        Coroutine::defer(fn () => $this->dispatchExistingBatch($batch));

        return $batch;
    }

    /**
     * Dispatch an existing batch.
     *
     * @throws Throwable
     */
    protected function dispatchExistingBatch(Batch $batch): void
    {
        try {
            $batch = $batch->add($this->jobs);
        } catch (Throwable $e) {
            // Keep the original failure in flight so cleanup errors retain its cancellation chain.
            try {
                throw $e;
            } finally {
                $this->deleteIfEmpty($batch);
            }
        }

        if ($batch === null) {
            return;
        }

        $events = $this->container->make(EventDispatcher::class);

        if ($events->hasListeners(BatchDispatched::class) && $batch->loadMissingJobCounts() !== null) {
            $events->dispatch(new BatchDispatched($batch));
        }
    }

    /**
     * Dispatch the batch if the given truth test passes.
     */
    public function dispatchIf(bool|Closure $boolean): ?Batch
    {
        return value($boolean) ? $this->dispatch() : null;
    }

    /**
     * Dispatch the batch unless the given truth test passes.
     */
    public function dispatchUnless(bool|Closure $boolean): ?Batch
    {
        return ! value($boolean) ? $this->dispatch() : null;
    }

    /**
     * Store the batch using the given repository.
     */
    protected function store(BatchRepository $repository): Batch
    {
        $batch = $repository->store($this);

        try {
            (new Collection($this->beforeCallbacks()))->each(function ($handler) use ($batch) {
                try {
                    return $handler($batch);
                } catch (Throwable $e) {
                    if (Coroutine::causedByCancellation($e)) {
                        throw $e;
                    }

                    if (function_exists('report')) {
                        report($e);
                    }
                }
            });
        } catch (Throwable $e) {
            // Dispatch cannot own cleanup until store returns the saved batch.
            try {
                throw $e;
            } finally {
                $this->deleteIfEmpty($batch, $repository);
            }
        }

        return $batch;
    }

    /**
     * Preserve an earlier addition when a later part of the initial dispatch fails.
     */
    protected function deleteIfEmpty(Batch $batch, ?BatchRepository $repository = null): void
    {
        $owner = $repository ?? $this->container->make(BatchRepository::class);
        if ($owner instanceof DatabaseBatchRepository) {
            $owner->deleteIfEmpty($batch->id);
        } elseif ($repository !== null) {
            $repository->delete($batch->id);
        } else {
            $batch->delete();
        }
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$batchableClasses = [];
    }
}
