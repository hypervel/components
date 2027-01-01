<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Support;

use DateTimeInterface;
use Generator;
use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Exceptions\CouldNotLogActivity;
use Hypervel\ActivityLog\Exceptions\InvalidConfiguration;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\NonCopyableContext;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder;
use Hypervel\Foundation\Testing\DatabaseTransactionsManager as TestingTransactionsManager;
use Hypervel\Support\Collection;
use RuntimeException;

use function array_key_first;
use function array_key_last;
use function array_keys;
use function array_slice;
use function count;
use function ksort;

class ActivityBuffer implements NonCopyableContext
{
    protected const string CONTEXT_KEY = '__activity-log.buffer';

    /** @var array<int, array<string, mixed>> */
    protected array $pending = [];

    /** @var array<int, array<string, mixed>> */
    protected array $staged = [];

    protected (ActivityContract&Model)|null $activity = null;

    protected ?Connection $connection = null;

    protected Builder $insertQuery;

    protected bool $pendingNeedsSorting = false;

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
        $this->ensurePersistenceTargetWasNotChanged($activity);

        $this->configuration->tenancyIntegration()?->prepareForWrite($activity);

        // Resolve the insert on the original target even if the default connection changes before flush.
        $this->insertQuery ??= $this->activityModel()->newQuery()->toBase();

        $record = $this->prepareForInsert($activity);
        $sequence = $this->nextSequence++;
        $connection = $this->activityConnection();

        if ($connection->hasApplicableTransaction()) {
            $connection->afterRollBack(function () use ($sequence): void {
                unset($this->staged[$sequence]);
            });

            $this->staged[$sequence] = $record;
            $this->registerLifecycle();

            $connection->afterCommit(function () use ($sequence): void {
                $record = $this->staged[$sequence];
                unset($this->staged[$sequence]);

                $this->enqueue($sequence, $record);
            });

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

        $this->ensureActivityConnectionIsNotTransacting();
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
        if ($this->pending === [] || $this->activityConnection()->hasApplicableTransaction()) {
            return false;
        }

        $this->orderPending();
        $firstStaged = array_key_first($this->staged);

        return $firstStaged === null || array_key_first($this->pending) < $firstStaged;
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
        if ($this->pending !== [] && $sequence < array_key_last($this->pending)) {
            $this->pendingNeedsSorting = true;
        }
        $this->pending[$sequence] = $record;
        $this->registerLifecycle();

        $connection = $this->activityConnection();
        if ($connection->transactionLevel() > 0) {
            try {
                $this->drainPending();
            } finally {
                // An earlier staged row or failed batch can leave this row in memory past rollback.
                $manager = $connection->getTransactionManager();
                if (isset($this->pending[$sequence]) && $manager instanceof TestingTransactionsManager) {
                    $wrapper = $manager->wrappingTransactionFor($this->activityConnectionName());
                    $wrapper?->addCallbackForRollback(function () use ($sequence): void {
                        unset($this->pending[$sequence]);
                    });
                }
            }
        } elseif ($this->staged === [] && count($this->pending) >= $this->batchSize()) {
            $this->flushBatch();
        }
    }

    /**
     * Drain every transaction-resolved activity.
     */
    protected function drainPending(): void
    {
        while ($this->canFlush()) {
            $this->flushBatch();
        }
    }

    /**
     * Restore call order after transaction callbacks promoted rows out of sequence.
     */
    protected function orderPending(): void
    {
        if ($this->pendingNeedsSorting) {
            ksort($this->pending);
            $this->pendingNeedsSorting = false;
        }
    }

    /**
     * Flush one bounded batch preceding the earliest unresolved activity.
     */
    protected function flushBatch(): void
    {
        $this->orderPending();
        $firstStaged = array_key_first($this->staged);
        $records = [];

        // Claim the batch before writing so reentrant callbacks cannot insert it again.
        // Keep it removed on failure: if the commit outcome is unknown, a retry can duplicate rows.
        foreach (array_slice($this->pending, 0, $this->batchSize(), preserve_keys: true) as $sequence => $record) {
            if ($firstStaged !== null && $sequence >= $firstStaged) {
                break;
            }

            $records[] = $record;
            unset($this->pending[$sequence]);
        }

        $tenancy = $this->configuration->tenancyIntegration();
        $model = $this->activityModel();
        $connection = $this->activityConnection();

        if ($tenancy === null || ! $tenancy->ownsModel($model)) {
            $connection->transaction(function () use ($records): void {
                foreach ($this->groupConsecutiveByColumns($records) as $group) {
                    $this->insertGroup($group);
                }
            });

            return;
        }

        $ownerKeys = $tenancy->extractOwnerKeys($records, $model::class);
        $partitionColumn = $tenancy->requiresPerOwnerSession($connection) ? 'tenant_id' : null;

        $tenancy->withinOwnerTransaction(
            $connection,
            $model::class,
            $ownerKeys,
            function (array $writable) use ($tenancy, $records, $partitionColumn): void {
                foreach ($this->groupConsecutiveByColumns($records, $partitionColumn) as $group) {
                    if ($partitionColumn === null) {
                        $this->insertGroup($group);

                        continue;
                    }

                    /** @var string $owner */
                    $owner = $group[0][$partitionColumn];

                    $tenancy->forOwner($writable[$owner], fn () => $this->insertGroup($group));
                }
            },
        );
    }

    /**
     * Insert one grouped batch of prepared records.
     *
     * @param list<array<string, mixed>> $group
     */
    protected function insertGroup(array $group): void
    {
        if (! (clone $this->insertQuery)->insert($group)) {
            throw CouldNotLogActivity::activityCouldNotBePersisted();
        }
    }

    /**
     * Group adjacent records that have the same columns and optional partition owner.
     *
     * @param list<array<string, mixed>> $records
     * @return Generator<int, list<array<string, mixed>>>
     */
    protected function groupConsecutiveByColumns(array $records, ?string $partitionColumn = null): Generator
    {
        /** @var null|list<string> $columns */
        $columns = null;
        $owner = null;
        $group = [];

        foreach ($records as $record) {
            $recordColumns = array_keys($record);
            $recordOwner = $partitionColumn !== null ? ($record[$partitionColumn] ?? null) : null;

            if ($columns !== null && ($recordColumns !== $columns || $recordOwner !== $owner)) {
                yield $group;
                $group = [];
            }

            $columns = $recordColumns;
            $owner = $recordOwner;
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

        $activity = clone $activity;
        if ($activity->usesTimestamps()) {
            $activity->updateTimestamps();
        }

        $attributes = [];

        foreach ($activity->getDatabaseAttributesForInsert() as $key => $value) {
            if ($value instanceof Collection) {
                $attributes[$key] = $value->toJson();
            } elseif ($value instanceof DateTimeInterface) {
                $attributes[$key] = $activity->fromDateTime($value);
            } else {
                $attributes[$key] = $value;
            }
        }

        ksort($attributes, SORT_STRING);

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

        return $this->connectionName = ConnectionName::requireWritable($this->activityConnection()->getNameWithReadWriteType())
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
     * Ensure the activity still targets the configured connection and table.
     *
     * All rows in this buffer share an insert target and its transaction callbacks.
     */
    protected function ensurePersistenceTargetWasNotChanged(ActivityContract&Model $activity): void
    {
        $expectedConnection = $this->activityConnectionName();
        $expectedTable = $this->activityTable();
        $actualConnection = $activity->getConnection()->getNameWithReadWriteType();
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
    protected function ensureActivityConnectionIsNotTransacting(): void
    {
        if ($this->activityConnection()->hasApplicableTransaction()) {
            throw CouldNotLogActivity::activityBufferCannotBeFlushedDuringTransaction();
        }
    }
}
