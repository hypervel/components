<?php

declare(strict_types=1);

namespace Hypervel\Bus;

use Hypervel\Container\Container;
use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Bus\QueueingDispatcher;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Bus\Dispatchable;
use Hypervel\Queue\Attributes\Connection;
use Hypervel\Queue\Attributes\Queue as QueueAttribute;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Support\Collection;
use Throwable;

use function array_shift;
use function is_array;
use function unserialize;

class ChainedBatch implements ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * The collection of batched jobs.
     *
     * @var Collection<array-key, mixed>
     */
    public Collection $jobs;

    /**
     * The name of the batch.
     */
    public string $name;

    /**
     * The batch options.
     *
     * @var array<string, mixed>
     */
    public array $options;

    /**
     * Create a new chained batch instance.
     */
    public function __construct(PendingBatch $batch)
    {
        $this->jobs = static::prepareNestedBatches($batch->jobs);

        $this->name = $batch->name;
        $this->options = $batch->options;

        $this->queue = $batch->queue();
        $this->connection = $batch->connection();
    }

    /**
     * Prepare any nested batches within the given collection of jobs.
     *
     * @param Collection<array-key, mixed> $jobs
     * @return Collection<int, mixed>
     */
    public static function prepareNestedBatches(Collection $jobs): Collection
    {
        return $jobs->filter()->values()->map(fn ($job) => match (true) {
            is_array($job) => static::prepareNestedBatches(new Collection($job))->all(),
            $job instanceof Collection => static::prepareNestedBatches($job),
            $job instanceof PendingBatch => new ChainedBatch($job),
            default => $job,
        });
    }

    /**
     * Handle the job.
     */
    public function handle(): void
    {
        $this->attachRemainderOfChainToEndOfBatch(
            $this->toPendingBatch()
        )->dispatch();
    }

    /**
     * Convert the chained batch instance into a pending batch.
     */
    public function toPendingBatch(): PendingBatch
    {
        /** @var QueueingDispatcher $dispatcher */
        $dispatcher = Container::getInstance()->make(Dispatcher::class);

        $batch = $dispatcher->batch($this->jobs);

        $batch->name = $this->name;
        $batch->options = $this->options;

        if ($this->queue !== null && $this->queue !== '') {
            $batch->onQueue($this->queue);
        }

        if ($this->connection !== null && $this->connection !== '') {
            $batch->onConnection($this->connection);
        }

        foreach ($this->chainCatchCallbacks ?? [] as $callback) {
            $batch->catch(function (Batch $batch, ?Throwable $exception) use ($callback) {
                if (! $batch->allowsFailures()) {
                    $callback($exception);
                }
            });
        }

        return $batch;
    }

    /**
     * Move the remainder of the chain to a "finally" batch callback.
     */
    protected function attachRemainderOfChainToEndOfBatch(PendingBatch $batch): PendingBatch
    {
        if (! empty($this->chained)) {
            $next = unserialize(array_shift($this->chained));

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

            $batch->finally(function (Batch $batch) use ($next) {
                if (! $batch->cancelled()) {
                    Container::getInstance()->make(Dispatcher::class)->dispatch($next);
                }
            });

            $this->chained = [];
        }

        return $batch;
    }
}
