<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Purge;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\Query\Builder;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantPurged;
use Hypervel\Tenancy\Events\TenantPurging;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantPurgeRecord;
use Hypervel\Tenancy\Resolution\TenantBindingFieldFormatter;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantExternalStateCleanupResult;
use Hypervel\Tenancy\TenantRepository;
use RuntimeException;
use Throwable;

class TenantPurger
{
    /**
     * Create the tenant purger.
     */
    public function __construct(
        protected Repository $config,
        protected DataOperationPreflight $preflight,
        protected TenantExternalStatePurger $externalState,
        protected TenantRepository $repository,
        protected TenantBindingFieldFormatter $bindingFields,
        protected TenancyManager $tenancy,
        protected Dispatcher $events,
        protected ExceptionHandler $exceptions,
    ) {
    }

    /**
     * Run one bounded purge delivery.
     *
     * @param array<string, int> $tableStats
     */
    public function purge(
        string $tenantKey,
        string $operationUuid,
        array $tableStats = [],
        bool $initial = false,
    ): PurgeDeliveryResult {
        return $this->tenancy->withoutTenantScope(
            fn (): PurgeDeliveryResult => $this->run(
                tenantKey: $tenantKey,
                operationUuid: $operationUuid,
                tableStats: $tableStats,
                initial: $initial,
                ordinaryPurge: true,
            ),
        );
    }

    /**
     * Run one bounded stale-import-shell cleanup delivery.
     *
     * @param array<string, int> $tableStats
     */
    public function discardImportShell(
        string $tenantKey,
        string $operationUuid,
        string $expectedStaleManifestHash,
        array $tableStats = [],
        bool $initial = false,
    ): PurgeDeliveryResult {
        return $this->tenancy->withoutTenantScope(
            fn (): PurgeDeliveryResult => $this->run(
                tenantKey: $tenantKey,
                operationUuid: $operationUuid,
                tableStats: $tableStats,
                initial: $initial,
                ordinaryPurge: false,
                expectedStaleManifestHash: $expectedStaleManifestHash,
            ),
        );
    }

    /**
     * Return the matching durable purge result, if it exists.
     */
    public function completedResult(
        string $tenantKey,
        string $operationUuid,
    ): ?PurgeDeliveryResult {
        $record = (new TenantPurgeRecord)
            ->setConnection($this->connection()->getName())
            ->newQuery()
            ->whereKey($operationUuid)
            ->first();

        if (
            $record === null
            || $record->target_tenant_id !== $tenantKey
        ) {
            return null;
        }

        return new PurgeDeliveryResult(
            completed: true,
            tableStats: $record->table_stats,
            initialStageCompleted: true,
        );
    }

    /**
     * Execute one bounded destructive delivery.
     *
     * @param array<string, int> $tableStats
     */
    protected function run(
        string $tenantKey,
        string $operationUuid,
        array $tableStats,
        bool $initial,
        bool $ordinaryPurge,
        ?string $expectedStaleManifestHash = null,
    ): PurgeDeliveryResult {
        $tenant = $this->findTenant($tenantKey);

        if ($tenant === null) {
            return $ordinaryPurge
                ? $this->completedPurge($tenantKey, $operationUuid)
                : new PurgeDeliveryResult(
                    completed: true,
                    tableStats: $tableStats,
                    initialStageCompleted: true,
                );
        }

        $nodes = $ordinaryPurge
            ? $this->preflight->validateForPurge()
            : $this->preflight->validateSchemaAndQueue();
        $tenant = $this->fenceForDestruction(
            $tenant,
            $operationUuid,
            $ordinaryPurge,
            $expectedStaleManifestHash,
        );

        if ($initial) {
            if ($ordinaryPurge) {
                $cleanup = $this->cleanExternalState($tenant, $tableStats);

                if ($cleanup !== null) {
                    return $cleanup;
                }
            }

            if (
                $ordinaryPurge
                && $this->events->hasListeners(TenantPurging::class)
            ) {
                $this->events->dispatch(new TenantPurging(
                    $tenantKey,
                    $operationUuid,
                    $tableStats,
                ));
            }

            $this->externalState->deleteFiles($tenant);
        }

        $remainingChunks = $this->config->integer(
            'tenancy.data_operations.chunks_per_delivery',
        );

        foreach ($nodes as $node) {
            $columns = $node->deferredColumns();

            if ($columns === []) {
                continue;
            }

            while (true) {
                $affected = $this->clearDeferredReferences(
                    $node,
                    $columns,
                    $tenantKey,
                );

                if ($affected === 0) {
                    break;
                }

                if (--$remainingChunks === 0) {
                    return new PurgeDeliveryResult(
                        completed: false,
                        tableStats: $tableStats,
                        initialStageCompleted: true,
                    );
                }
            }
        }

        $rootTable = $this->tenantModel()->getTable();

        foreach (array_reverse($nodes) as $node) {
            if ($node->table === $rootTable) {
                continue;
            }

            while (true) {
                $affected = $node->purge === PurgeStrategy::ViaModel
                    ? $this->purgeModelChunk($node, $tenant)
                    : $this->purgeRawChunk($node, $tenantKey);

                if ($affected === 0) {
                    break;
                }

                $tableStats[$node->table] = (
                    $tableStats[$node->table] ?? 0
                ) + $affected;

                if (--$remainingChunks === 0) {
                    return new PurgeDeliveryResult(
                        completed: false,
                        tableStats: $tableStats,
                        initialStageCompleted: true,
                    );
                }
            }
        }

        $this->externalState->deleteExternalState($tenant);

        return $ordinaryPurge
            ? $this->finalizePurge(
                $tenant,
                $operationUuid,
                $tableStats,
                $rootTable,
            )
            : $this->finalizeDiscard(
                $tenant,
                $tableStats,
                $rootTable,
            );
    }

    /**
     * Advance every registered external-state cleaner once.
     *
     * @param array<string, int> $tableStats
     * @return null|PurgeDeliveryResult null when every cleaner completed,
     *                                  otherwise the unfinished delivery
     */
    protected function cleanExternalState(
        Tenant $tenant,
        array $tableStats,
    ): ?PurgeDeliveryResult {
        foreach ($this->preflight->externalStateCleaners() as $cleaner) {
            $result = $this->tenancy->forTenant(
                $tenant,
                fn (): TenantExternalStateCleanupResult => $this->tenancy
                    ->withExternalStateCleanup(
                        fn (): TenantExternalStateCleanupResult => $cleaner
                            ->clean($tenant),
                    ),
            );

            if (! $result->completed) {
                return new PurgeDeliveryResult(
                    completed: false,
                    tableStats: $tableStats,
                    initialStageCompleted: false,
                    blockedBy: $result->blocked ? $cleaner::class : null,
                );
            }
        }

        return null;
    }

    /**
     * Fence the target against ordinary writes before destruction.
     */
    public function fenceForDestruction(
        Tenant $tenant,
        string $operationUuid,
        bool $ordinaryPurge,
        ?string $expectedStaleManifestHash = null,
    ): Tenant {
        $connection = $tenant->getConnection();

        return $connection->transaction(function () use (
            $tenant,
            $operationUuid,
            $ordinaryPurge,
            $expectedStaleManifestHash,
        ): Tenant {
            /** @var null|Tenant $locked */
            $locked = $tenant->newQuery()
                ->whereKey($tenant->getTenantKey())
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw TenantDataOperationException::purgeStateMissing(
                    $tenant->getTenantKey(),
                    $operationUuid,
                );
            }

            if ($locked->isLandlord()) {
                throw TenantDataOperationException::purgeNotAllowed(
                    $locked->getTenantKey(),
                    $locked->getTenantStatus(),
                );
            }

            if ($locked->getTenantStatus() === TenantStatus::Provisioning) {
                if (
                    ! $ordinaryPurge
                    && (
                        $expectedStaleManifestHash === null
                        || $locked->imported_manifest_hash
                            !== $expectedStaleManifestHash
                    )
                ) {
                    throw TenantImportException::staleShellChanged(
                        $locked->getTenantKey(),
                    );
                }

                $fencedAt = CarbonImmutable::now();

                $locked->withLifecycleMutation(
                    function () use ($locked, $fencedAt): void {
                        $locked->status = TenantStatus::Archived;
                        $locked->archived_at = $fencedAt;
                        $locked->purge_eligible_at = $fencedAt;
                        $locked->imported_manifest_hash = null;
                        $locked->save();
                    },
                );

                return $locked;
            }

            if (! $ordinaryPurge) {
                if (
                    $expectedStaleManifestHash === null
                    || $locked->getTenantStatus()
                        !== TenantStatus::Archived
                    || $locked->imported_manifest_hash !== null
                ) {
                    throw TenantImportException::staleShellChanged(
                        $locked->getTenantKey(),
                    );
                }

                return $locked;
            }

            if (! $locked->isOrdinaryPurgeEligible()) {
                throw TenantDataOperationException::purgeNotAllowed(
                    $locked->getTenantKey(),
                    $locked->getTenantStatus(),
                );
            }

            return $locked;
        });
    }

    /**
     * Clear one bounded deferred-reference chunk.
     *
     * @param list<string> $columns
     */
    protected function clearDeferredReferences(
        TenantTableNode $node,
        array $columns,
        string $tenantKey,
    ): int {
        $values = array_fill_keys($columns, null);

        return $this->connection()
            ->table($node->table)
            ->where('tenant_id', $tenantKey)
            ->where(function (Builder $query) use ($columns): void {
                foreach ($columns as $column) {
                    $query->orWhereNotNull($column);
                }
            })
            ->limit($this->chunkSize())
            ->update($values);
    }

    /**
     * Delete one bounded raw-query chunk.
     */
    protected function purgeRawChunk(
        TenantTableNode $node,
        string $tenantKey,
    ): int {
        return $this->connection()
            ->table($node->table)
            ->where('tenant_id', $tenantKey)
            ->limit($this->chunkSize())
            ->delete();
    }

    /**
     * Delete one bounded model-observed chunk.
     */
    protected function purgeModelChunk(
        TenantTableNode $node,
        Tenant $tenant,
    ): int {
        $modelClass = $node->purgeModel;

        if ($modelClass === null) {
            throw new RuntimeException(
                "Tenant table [{$node->table}] uses model-observed purge without a model class. Register its purge model before retrying.",
            );
        }

        // Model observers need the target partition even during privileged deletion.
        return $this->tenancy->forTenant(
            $tenant,
            fn (): int => $this->tenancy->withoutTenantScope(function () use ($modelClass, $node, $tenant): int {
                $model = new $modelClass;

                return $model->getConnection()->transaction(
                    function () use ($model, $node, $tenant): int {
                        $query = $model->newQuery()
                            ->where('tenant_id', $tenant->getTenantKey());
                        $query->getQuery()
                            ->orderBy($model->getQualifiedKeyName())
                            ->limit($this->chunkSize());
                        $models = $query->getModels();
                        $deleted = 0;

                        foreach ($models as $candidate) {
                            if (! $candidate->delete()) {
                                $modelClass = $candidate::class;

                                throw new RuntimeException(
                                    "Deletion of model [{$modelClass}] from tenant table [{$node->table}] was cancelled. Repair its deleting listener or select a raw purge policy before retrying.",
                                );
                            }

                            ++$deleted;
                        }

                        return $deleted;
                    },
                );
            }),
        );
    }

    /**
     * Commit the durable purge fact and delete the tenant root.
     *
     * @param array<string, int> $tableStats
     */
    protected function finalizePurge(
        Tenant $tenant,
        string $operationUuid,
        array $tableStats,
        string $rootTable,
    ): PurgeDeliveryResult {
        $connection = $tenant->getConnection();
        $cacheKeys = $this->tenantCacheKeys($tenant);
        $newlyCompleted = false;

        $result = $connection->transaction(function () use (
            $tenant,
            $operationUuid,
            $tableStats,
            $rootTable,
            $connection,
            &$newlyCompleted,
        ): PurgeDeliveryResult {
            /** @var null|Tenant $locked */
            $locked = $tenant->newQuery()
                ->whereKey($tenant->getTenantKey())
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return $this->completedPurge(
                    $tenant->getTenantKey(),
                    $operationUuid,
                );
            }

            $tableStats[$rootTable] = (
                $tableStats[$rootTable] ?? 0
            ) + 1;
            $record = new TenantPurgeRecord;
            $record->setConnection($connection->getName());
            $record->forceFill([
                'id' => $operationUuid,
                'target_tenant_id' => $tenant->getTenantKey(),
                'table_stats' => $tableStats,
                'completed_at' => CarbonImmutable::now(),
            ])->save();

            $deleted = $connection->table($rootTable)
                ->where($tenant->getKeyName(), $tenant->getTenantKey())
                ->delete();

            if ($deleted !== 1) {
                throw TenantDataOperationException::purgeStateMissing(
                    $tenant->getTenantKey(),
                    $operationUuid,
                );
            }

            $newlyCompleted = true;

            return new PurgeDeliveryResult(
                completed: true,
                tableStats: $tableStats,
                initialStageCompleted: true,
            );
        });

        $this->repository->forgetMany($cacheKeys);

        if (
            $newlyCompleted
            && $this->events->hasListeners(TenantPurged::class)
        ) {
            try {
                $this->events->dispatch(new TenantPurged(
                    $tenant->getTenantKey(),
                    $operationUuid,
                    $result->tableStats,
                ));
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    throw $throwable;
                }

                $this->exceptions->report($throwable);
            }
        }

        return $result;
    }

    /**
     * Delete a stale import shell without writing a purge audit fact.
     *
     * @param array<string, int> $tableStats
     */
    protected function finalizeDiscard(
        Tenant $tenant,
        array $tableStats,
        string $rootTable,
    ): PurgeDeliveryResult {
        $cacheKeys = $this->tenantCacheKeys($tenant);
        $deleted = $tenant->getConnection()->transaction(
            function () use ($tenant, $rootTable): int {
                /** @var null|Tenant $locked */
                $locked = $tenant->newQuery()
                    ->whereKey($tenant->getTenantKey())
                    ->lockForUpdate()
                    ->first();

                if ($locked === null) {
                    return 0;
                }

                return $tenant->getConnection()
                    ->table($rootTable)
                    ->where(
                        $tenant->getKeyName(),
                        $tenant->getTenantKey(),
                    )
                    ->delete();
            },
        );

        if ($deleted === 1) {
            $tableStats[$rootTable] = (
                $tableStats[$rootTable] ?? 0
            ) + 1;
        }

        $this->repository->forgetMany($cacheKeys);

        return new PurgeDeliveryResult(
            completed: true,
            tableStats: $tableStats,
            initialStageCompleted: true,
        );
    }

    /**
     * Return the durable result of an already-completed purge.
     */
    protected function completedPurge(
        string $tenantKey,
        string $operationUuid,
    ): PurgeDeliveryResult {
        $result = $this->completedResult($tenantKey, $operationUuid);

        if ($result === null) {
            throw TenantDataOperationException::purgeStateMissing(
                $tenantKey,
                $operationUuid,
            );
        }

        return $result;
    }

    /**
     * Find the tenant root without scoped application queries.
     */
    protected function findTenant(string $tenantKey): ?Tenant
    {
        return $this->tenantModel()->newQuery()
            ->whereKey($tenantKey)
            ->first();
    }

    /**
     * Create the configured tenant model.
     */
    protected function tenantModel(): Tenant
    {
        $class = $this->config->string('tenancy.tenant_model');

        return new $class;
    }

    /**
     * Capture the tenant snapshot and physical binding cache keys.
     *
     * @return list<string>
     */
    protected function tenantCacheKeys(Tenant $tenant): array
    {
        $keys = [
            $this->repository->tenantCacheKey($tenant->getTenantKey()),
        ];
        /** @var list<string> $fields */
        $fields = $this->config->array(
            'tenancy.resolvers.path.allowed_binding_fields',
        );

        foreach ($fields as $field) {
            if (
                $field === 'id'
                || $field === 'short_key'
                || $tenant->getAttribute($field) === null
            ) {
                continue;
            }

            $keys[] = $this->repository->bindingCacheKey(
                $field,
                $this->bindingFields->format($tenant, $field),
            );
        }

        return $keys;
    }

    /**
     * Return the tenant database connection.
     */
    protected function connection(): Connection
    {
        return $this->tenantModel()->getConnection();
    }

    /**
     * Return the configured row-chunk size.
     */
    protected function chunkSize(): int
    {
        return $this->config->integer(
            'tenancy.data_operations.chunk_size',
        );
    }
}
