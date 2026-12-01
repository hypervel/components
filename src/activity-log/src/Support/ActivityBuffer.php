<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Support;

use DateTimeInterface;
use Generator;
use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Exceptions\CouldNotLogActivity;
use Hypervel\ActivityLog\Exceptions\InvalidConfiguration;
use Hypervel\Context\CoroutineContext;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Collection;
use RuntimeException;

class ActivityBuffer
{
    protected const string CONTEXT_KEY = '__activity-log.buffer';

    /** @var array<int, array<string, mixed>> */
    protected array $pending = [];

    /** @var array<int, array<string, mixed>> */
    protected array $staged = [];

    protected (ActivityContract&Model)|null $activity = null;

    protected ?Connection $connection = null;

    protected ?DatabaseTransactionsManager $transactionsManager = null;

    protected ?string $connectionName = null;

    protected ?string $table = null;

    protected ?int $batchSize = null;

    protected int $nextSequence = 0;

    protected bool $lifecycleRegistered = false;

    public function __construct(
        protected ActivityLogConfiguration $configuration,
    ) {
    }

    /**
     * Add an activity to the buffer.
     */
    public function add(ActivityContract&Model $activity): void
    {
        $this->assertPersistenceTargetWasNotChanged($activity);

        $record = $this->prepareForInsert($activity);
        $sequence = $this->nextSequence++;
        $connection = $this->activityConnection();

        if ($connection->transactionLevel() > 0) {
            $transactions = $this->transactionManager();
            $connectionName = $this->activityConnectionName();

            $this->staged[$sequence] = $record;
            $this->registerLifecycle();

            $transactions->addCallback(function () use ($sequence): void {
                $record = $this->staged[$sequence];
                unset($this->staged[$sequence]);

                $this->enqueue($sequence, $record);
            }, $connectionName);

            $transactions->addCallbackForRollback(function () use ($sequence): void {
                unset($this->staged[$sequence]);
            }, $connectionName);

            return;
        }

        $this->enqueue($sequence, $record);
    }

    /**
     * Flush every eligible buffered activity.
     */
    public function flush(): void
    {
        if (! $this->hasPending()) {
            return;
        }

        $this->assertActivityConnectionIsNotTransacting();
        $this->drainPending();
    }

    /**
     * Determine whether the buffer has any work.
     */
    public function hasPending(): bool
    {
        return $this->pending !== [] || $this->staged !== [];
    }

    /**
     * Determine whether buffered work can be flushed now.
     */
    public function canFlush(): bool
    {
        return $this->pending !== []
            && $this->activityConnection()->transactionLevel() === 0;
    }

    /**
     * Get the number of buffered activities.
     */
    public function count(): int
    {
        return count($this->pending) + count($this->staged);
    }

    /**
     * Get the buffer owned by the current coroutine.
     */
    public static function current(): ?self
    {
        $current = CoroutineContext::get(self::CONTEXT_KEY);

        return $current instanceof self ? $current : null;
    }

    /**
     * Finalize the current scope's activity buffer.
     */
    public static function finalizeCurrent(): void
    {
        self::current()?->flush();
    }

    /**
     * Enqueue a transaction-resolved record.
     *
     * @param array<string, mixed> $record
     */
    protected function enqueue(int $sequence, array $record): void
    {
        $this->pending[$sequence] = $record;
        $this->registerLifecycle();

        if ($this->staged === []
            && count($this->pending) >= $this->batchSize()) {
            $this->flushBatch();
        }
    }

    /**
     * Drain every transaction-resolved activity.
     */
    protected function drainPending(): void
    {
        while ($this->pending !== []) {
            $this->flushBatch();
        }
    }

    /**
     * Flush one bounded batch.
     */
    protected function flushBatch(): void
    {
        ksort($this->pending);

        $size = min(count($this->pending), $this->batchSize());
        $batch = array_slice($this->pending, 0, $size, preserve_keys: true);
        $sequences = array_keys($batch);
        $records = array_values($batch);
        $activity = $this->activityModel();
        $connection = $this->activityConnection();

        // Claim before writing: transaction callbacks and events may re-enter
        // the buffer, and must never observe or insert this in-flight batch.
        foreach ($sequences as $sequence) {
            unset($this->pending[$sequence]);
        }

        $connection->transaction(function () use ($activity, $records): void {
            foreach ($this->groupConsecutiveByColumns($records) as $group) {
                if (! $activity->newQuery()->toBase()->insert($group)) {
                    throw CouldNotLogActivity::activityCouldNotBePersisted();
                }
            }
        });
    }

    /**
     * Group adjacent records that have the same columns.
     *
     * @param list<array<string, mixed>> $records
     * @return Generator<int, list<array<string, mixed>>>
     */
    protected function groupConsecutiveByColumns(array $records): Generator
    {
        /** @var null|list<string> $columns */
        $columns = null;
        $group = [];

        foreach ($records as $record) {
            $recordColumns = array_keys($record);

            if ($columns !== null && $recordColumns !== $columns) {
                yield $group;
                $group = [];
            }

            $columns = $recordColumns;
            $group[] = $record;
        }

        if ($group !== []) {
            yield $group;
        }
    }

    /**
     * Prepare an activity for bulk insertion.
     *
     * @return array<string, mixed>
     */
    protected function prepareForInsert(ActivityContract&Model $activity): array
    {
        // Identity must remain visible on the returned model, while buffer-owned
        // timestamps below belong only to the row prepared for bulk insertion.
        if ($activity->usesUniqueIds()) {
            $activity->setUniqueIds();
        }

        $attributes = [];

        foreach ($activity->getAttributes() as $key => $value) {
            if ($value instanceof Collection) {
                $attributes[$key] = $value->toJson();
            } elseif ($value instanceof DateTimeInterface) {
                $attributes[$key] = $activity->fromDateTime($value);
            } else {
                $attributes[$key] = $value;
            }
        }

        if ($activity->usesTimestamps()) {
            $timestamp = null;

            foreach ([$activity->getCreatedAtColumn(), $activity->getUpdatedAtColumn()] as $column) {
                if ($column === null || array_key_exists($column, $attributes)) {
                    continue;
                }

                $timestamp ??= $activity->freshTimestampString();
                $attributes[$column] = $timestamp;
            }
        }

        ksort($attributes);

        return $attributes;
    }

    /**
     * Register this buffer with its lifecycle boundaries.
     */
    protected function registerLifecycle(): void
    {
        if ($this->lifecycleRegistered) {
            return;
        }

        CoroutineContext::set(self::CONTEXT_KEY, $this);

        // The activity connection must already be borrowed. Swoole runs defers
        // in reverse order, so finalization must precede pool release.
        if (Coroutine::inCoroutine()) {
            Coroutine::defer(static function (): void {
                self::finalizeCurrent();
            });
        }

        $this->lifecycleRegistered = true;
    }

    /**
     * Get the configured activity model.
     */
    protected function activityModel(): ActivityContract&Model
    {
        return $this->activity ??= $this->configuration->activityModelInstance();
    }

    /**
     * Get the activity database connection.
     */
    protected function activityConnection(): Connection
    {
        return $this->connection ??= $this->activityModel()->getConnection();
    }

    /**
     * Get the activity database connection name.
     */
    protected function activityConnectionName(): string
    {
        if ($this->connectionName !== null) {
            return $this->connectionName;
        }

        return $this->connectionName = $this->activityConnection()->getName()
            ?? throw new RuntimeException('The activity log database connection has not been named.');
    }

    /**
     * Get the activity table name.
     */
    protected function activityTable(): string
    {
        return $this->table ??= $this->activityModel()->getTable();
    }

    /**
     * Get the configured insert batch size.
     */
    protected function batchSize(): int
    {
        return $this->batchSize ??= $this->configuration->bufferBatchSize();
    }

    /**
     * Get the transaction manager used by the activity connection.
     */
    protected function transactionManager(): DatabaseTransactionsManager
    {
        return $this->transactionsManager ??= (
            $this->activityConnection()->getTransactionManager()
            ?? throw new RuntimeException('Transactions Manager has not been set.')
        );
    }

    /**
     * Ensure the activity still targets the configured connection and table.
     */
    protected function assertPersistenceTargetWasNotChanged(ActivityContract&Model $activity): void
    {
        $expectedConnection = $this->activityConnectionName();
        $expectedTable = $this->activityTable();
        $actualConnection = $activity->getConnection()->getName();
        $actualTable = $activity->getTable();

        if ($actualTable !== $expectedTable || $actualConnection !== $expectedConnection) {
            throw InvalidConfiguration::activityBufferTargetChanged(
                $activity::class,
                $expectedConnection,
                $expectedTable,
                $actualConnection,
                $actualTable,
            );
        }
    }

    /**
     * Ensure the activity transaction has completed before flushing.
     */
    protected function assertActivityConnectionIsNotTransacting(): void
    {
        if ($this->activityConnection()->transactionLevel() > 0) {
            throw CouldNotLogActivity::activityBufferCannotBeFlushedDuringTransaction();
        }
    }
}
