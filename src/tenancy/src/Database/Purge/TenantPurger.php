<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Purge;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\Query\Builder;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Cache\TenantAccessCache;
use Hypervel\Tenancy\Contracts\ResumableTenantExternalStateCleaner;
use Hypervel\Tenancy\Contracts\TenantArchiveParticipant;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Database\Archive\TenantArchiveResult;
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
use Hypervel\Tenancy\Support\ModelPersistence;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantExternalStateCleanupResult;
use Hypervel\Tenancy\TenantRepository;
use RuntimeException;
use Throwable;

use function array_fill_keys;
use function array_map;
use function array_reverse;
use function count;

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
        protected TenantAccessCache $accessCache,
        protected TenancyManager $tenancy,
        protected Dispatcher $events,
        protected ExceptionHandler $exceptions,
    ) {
    }

    /**
     * Run one bounded purge delivery.
     *
     * Pass initial: true until initialStageCompleted. The default resumes row
     * deletion without repeating the purge event or deleting files again.
     */
    public function purge(
        string $tenantKey,
        string $operationUuid,
        bool $initial = false,
        ?string $planFingerprint = null,
    ): PurgeDeliveryResult {
        return $this->tenancy->withoutTenantScope(
            fn (): PurgeDeliveryResult => $this->run(
                tenantKey: $tenantKey,
                operationUuid: $operationUuid,
                initial: $initial,
                ordinaryPurge: true,
                planFingerprint: $planFingerprint,
            ),
        );
    }

    /**
     * Run one bounded stale-import-shell cleanup delivery.
     *
     * A replacement starts with external cleanup, even when a previous attempt
     * already fenced the shell. Pass initial: false only to resume row deletion.
     */
    public function discardImportShell(
        string $tenantKey,
        string $operationUuid,
        string $expectedStaleManifestHash,
        bool $initial = true,
    ): PurgeDeliveryResult {
        return $this->tenancy->withoutTenantScope(
            fn (): PurgeDeliveryResult => $this->run(
                tenantKey: $tenantKey,
                operationUuid: $operationUuid,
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
            ->requireWriter()
            ->whereKey($operationUuid)
            ->whereNotNull('completed_at')
            ->first();

        if (
            $record === null
            || $record->target_tenant_id !== $tenantKey
        ) {
            return null;
        }

        return new PurgeDeliveryResult(
            completed: true,
            initialStageCompleted: true,
        );
    }

    /**
     * Execute one bounded destructive delivery.
     */
    protected function run(
        string $tenantKey,
        string $operationUuid,
        bool $initial,
        bool $ordinaryPurge,
        ?string $expectedStaleManifestHash = null,
        ?string $planFingerprint = null,
    ): PurgeDeliveryResult {
        if ($ordinaryPurge && ($completed = $this->resumeCompletedPurge($tenantKey, $operationUuid)) !== null) {
            return $completed;
        }

        $tenant = $this->findTenant($tenantKey);

        if ($tenant === null) {
            if ($ordinaryPurge) {
                throw TenantDataOperationException::purgeStateMissing($tenantKey, $operationUuid);
            }

            $this->repository->forgetMany([$this->repository->tenantCacheKey($tenantKey)]);

            return new PurgeDeliveryResult(completed: true, initialStageCompleted: true);
        }

        $nodes = $this->preflight->validateSchemaAndQueue();
        $cleaners = [];
        $state = $tenant->import_finalization;
        $participants = [];
        if (! $ordinaryPurge && $initial && isset($state['participants'])) {
            $registered = $this->preflight->archiveParticipants();
            foreach ($state['participants'] as $key) {
                $participants[$key] = $registered[$key]
                    ?? throw TenantImportException::incompatibleDestination("missing cleanup owner for dataset [{$key}]");
            }
        }
        if ($ordinaryPurge || ($initial && (isset($state['roots']) || isset($state['skipped_rows'])))) {
            $cleaners = $this->preflight->validateExternalStateCleaners(discardingImport: ! $ordinaryPurge);
        }
        if ($planFingerprint !== null) {
            $plan = new TenantPurgePlan(array_map(TenantPurgePlanTable::fromNode(...), $nodes));
            if ($planFingerprint !== $plan->fingerprint()) {
                throw TenantDataOperationException::purgePlanChanged($tenantKey);
            }
        }

        [$tenant, $record] = $this->prepareForDestruction($tenant, $operationUuid, $ordinaryPurge, $expectedStaleManifestHash);

        if ($initial) {
            if ($participants !== []) {
                $remaining = $this->discardDatasets($tenant, $participants);
                if ($remaining !== null) {
                    return $remaining;
                }
            }

            $cleanup = null;
            if ($record !== null) {
                $cleanup = $this->cleanExternalState($tenant, $cleaners, $record->cleaner_progress, static function (array $progress) use ($record): void {
                    $record->cleaner_progress = $progress;
                    ModelPersistence::save($record);
                });
            } elseif ($cleaners !== []) {
                $cleanup = $this->cleanExternalState(
                    $tenant,
                    $cleaners,
                    $tenant->import_finalization['cleaner_progress'] ?? [],
                    fn (array $progress) => $this->saveDiscardProgress($tenant, 'cleaner_progress', $progress),
                );
            }

            if ($cleanup !== null) {
                return $cleanup;
            }

            if ($ordinaryPurge && $this->events->hasListeners(TenantPurging::class)) {
                $this->events->dispatch(new TenantPurging($tenantKey, $operationUuid));
            }

            if ($ordinaryPurge || isset($tenant->import_finalization['roots'])) {
                $this->externalState->deleteFiles($tenant);
            }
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
                $affected = $this->purgeTableChunk($node, $tenant, $record);

                if ($affected === 0) {
                    break;
                }

                if (--$remainingChunks === 0) {
                    return new PurgeDeliveryResult(
                        completed: false,
                        initialStageCompleted: true,
                    );
                }
            }
        }

        $this->externalState->deleteExternalState($tenant);

        foreach ($this->preflight->cacheInvalidators() as $invalidator) {
            $invalidator->invalidateTenantCache($tenantKey);
        }

        return $record === null
            ? $this->finalizeDiscard($tenant, $rootTable)
            : $this->finalizePurge($tenant, $record, $rootTable);
    }

    /**
     * Give every unfinished dataset one pass before removing any of its inputs.
     *
     * @param array<array-key, TenantArchiveParticipant> $participants
     */
    private function discardDatasets(Tenant $tenant, array $participants): ?PurgeDeliveryResult
    {
        $completed = $tenant->import_finalization['discarded_participants'] ?? [];
        $blockedBy = null;
        foreach ($participants as $key => $participant) {
            if (isset($completed[$key])) {
                continue;
            }

            ConnectionResolver::releaseIdleConnections();
            $result = $this->tenancy->forTenant(
                $tenant,
                fn (): TenantArchiveResult => $this->tenancy->withExternalStateCleanup(
                    // @phpstan-ignore argument.type (a shell being discarded has its manifest hash)
                    static fn (): TenantArchiveResult => $participant->discard($tenant, $tenant->imported_manifest_hash),
                ),
            );
            if ($result->completed) {
                $completed[$key] = true;
                $this->saveDiscardProgress($tenant, 'discarded_participants', $completed);
            } elseif ($result->blocked) {
                $blockedBy ??= "participant:{$key}";
            }
        }

        return count($completed) === count($participants) ? null : new PurgeDeliveryResult(false, false, $blockedBy);
    }

    /**
     * Advance pending external-state cleaners once, checkpointing each completed class or cursor.
     *
     * @param list<TenantExternalStateCleaner> $cleaners
     * @param array<class-string<TenantExternalStateCleaner>, array<string, mixed>|true> $progress
     * @param Closure(array<class-string<TenantExternalStateCleaner>, array<string, mixed>|true>): void $save
     * @return null|PurgeDeliveryResult null when every cleaner completed,
     *                                  otherwise the unfinished delivery
     */
    protected function cleanExternalState(
        Tenant $tenant,
        array $cleaners,
        array $progress,
        Closure $save,
    ): ?PurgeDeliveryResult {
        /** @var array<class-string<TenantExternalStateCleaner>, list<TenantExternalStateCleaner>> $pendingByClass */
        $pendingByClass = [];

        foreach ($cleaners as $cleaner) {
            $class = $cleaner::class;

            if (($progress[$class] ?? null) === true) {
                continue;
            }

            $pendingByClass[$class][] = $cleaner;
        }

        if ($pendingByClass === []) {
            return null;
        }

        $allCompleted = true;
        $firstBlockedBy = null;

        foreach ($pendingByClass as $class => $cleaners) {
            $classCompleted = true;
            $progressChanged = false;
            /** @var array<string, mixed> $savedCursor */
            $savedCursor = $progress[$class] ?? [];

            foreach ($cleaners as $cleaner) {
                ConnectionResolver::releaseIdleConnections();
                $result = $this->tenancy->forTenant(
                    $tenant,
                    fn (): TenantExternalStateCleanupResult => $this->tenancy
                        ->withExternalStateCleanup(
                            fn (): TenantExternalStateCleanupResult => $cleaner instanceof ResumableTenantExternalStateCleaner
                                ? $cleaner->clean($tenant, $savedCursor)
                                : $cleaner->clean($tenant),
                        ),
                );

                if (! $result->completed) {
                    $classCompleted = false;
                    $allCompleted = false;

                    if ($result->blocked) {
                        $firstBlockedBy ??= $class;
                    } elseif (
                        $cleaner instanceof ResumableTenantExternalStateCleaner
                        && $result->cursor !== null
                        && $result->cursor !== $savedCursor
                    ) {
                        $progress[$class] = $result->cursor;
                        $progressChanged = true;
                    }
                }
            }

            if ($classCompleted) {
                $progress[$class] = true;
                $progressChanged = true;
            }

            if ($progressChanged) {
                $save($progress);
            }
        }

        if ($allCompleted) {
            return null;
        }

        return new PurgeDeliveryResult(
            completed: false,
            initialStageCompleted: false,
            blockedBy: $firstBlockedBy,
        );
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
        return $this->prepareForDestruction($tenant, $operationUuid, $ordinaryPurge, $expectedStaleManifestHash)[0];
    }

    /**
     * Fence the tenant and open its durable progress record in the same transaction.
     *
     * @return array{Tenant, ?TenantPurgeRecord}
     */
    protected function prepareForDestruction(
        Tenant $tenant,
        string $operationUuid,
        bool $ordinaryPurge,
        ?string $expectedStaleManifestHash = null,
    ): array {
        $connection = $tenant->getConnection();

        return $connection->transaction(function () use (
            $tenant,
            $operationUuid,
            $ordinaryPurge,
            $expectedStaleManifestHash,
            $connection,
        ): array {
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

            if ($ordinaryPurge) {
                if (! $locked->isOrdinaryPurgeEligible()) {
                    throw TenantDataOperationException::purgeNotAllowed(
                        $locked->getTenantKey(),
                        $locked->getTenantStatus(),
                    );
                }
            } elseif ($locked->isLandlord()
                || $locked->activated_at !== null
                || $expectedStaleManifestHash === null
                || $locked->imported_manifest_hash !== $expectedStaleManifestHash
                || ($locked->status !== TenantStatus::Provisioning && ! $locked->isDiscardingImportShell())) {
                throw TenantImportException::staleShellChanged($locked->getTenantKey());
            }

            $locked->withLifecycleMutation(static function () use ($locked, $ordinaryPurge): void {
                if ($ordinaryPurge && ($locked->status === TenantStatus::Provisioning || $locked->isDiscardingImportShell())) {
                    $locked->imported_manifest_hash = null;
                    $locked->import_finalization = null;
                }

                $locked->purge_started_at ??= CarbonImmutable::now();
                if ($locked->status === TenantStatus::Provisioning) {
                    $locked->status = TenantStatus::Archived;
                    $locked->archived_at = $locked->purge_started_at;
                    $locked->purge_eligible_at = $locked->purge_started_at;
                }

                if ($locked->isDirty()) {
                    ModelPersistence::save($locked);
                }
            });

            $record = $ordinaryPurge
                ? TenantPurgeRecord::on($connection->getName())->firstOrNew(
                    ['id' => $operationUuid, 'target_tenant_id' => $locked->getTenantKey()],
                    ['table_stats' => [], 'cleaner_progress' => []],
                )
                : null;

            if ($record !== null && ! $record->exists) {
                ModelPersistence::save($record);
            }

            return [$locked, $record];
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
     * Persist the deletion count in the same transaction as its rows.
     */
    protected function purgeTableChunk(TenantTableNode $node, Tenant $tenant, ?TenantPurgeRecord $record): int
    {
        $viaModel = $node->purge === PurgeStrategy::ViaModel;
        $key = $tenant->getTenantKey();

        if (! $viaModel && $record === null) {
            return $this->purgeRawChunk($node, $key);
        }

        $delete = fn (): int => $tenant->getConnection()->transaction(function () use ($viaModel, $node, $key, $record): int {
            $affected = $viaModel ? $this->purgeModelChunk($node, $key) : $this->purgeRawChunk($node, $key);
            if ($affected > 0 && $record !== null) {
                $stats = $record->table_stats;
                $stats[$node->table] = ($stats[$node->table] ?? 0) + $affected;
                $record->table_stats = $stats;
                ModelPersistence::save($record);
            }

            return $affected;
        });

        // Commit model observers' work while their tenant is still current.
        return $viaModel
            ? $this->tenancy->forTenant($tenant, fn (): int => $this->tenancy->withoutTenantScope($delete))
            : $delete();
    }

    /**
     * Delete one bounded raw-query chunk.
     */
    protected function purgeRawChunk(
        TenantTableNode $node,
        string $tenantKey,
    ): int {
        $invalidator = $this->accessCache->tableInvalidator($node->table);
        $rawPurgeColumn = $invalidator['rawPurgeColumn'] ?? null;

        if ($invalidator === null || $rawPurgeColumn === null) {
            return $this->connection()
                ->table($node->table)
                ->where('tenant_id', $tenantKey)
                ->limit($this->chunkSize())
                ->delete();
        }

        $connection = $this->connection();
        $values = $connection->table($node->table)
            ->requireWriter()
            ->where('tenant_id', $tenantKey)
            ->orderBy($rawPurgeColumn)
            ->limit($this->chunkSize())
            ->pluck($rawPurgeColumn)
            ->all();

        if ($values === []) {
            return 0;
        }

        $deleted = $connection->table($node->table)
            ->where('tenant_id', $tenantKey)
            ->whereIn($rawPurgeColumn, $values)
            ->delete();

        $keys = [];
        foreach ($values as $value) {
            $key = ($invalidator['cacheKey'])($tenantKey, [$rawPurgeColumn => $value]);

            if ($key !== null) {
                $keys[] = $key;
            }
        }

        $this->accessCache->forgetAfterCommit($connection, $keys);

        return $deleted;
    }

    /**
     * Delete one bounded model-observed chunk.
     */
    protected function purgeModelChunk(
        TenantTableNode $node,
        string $tenantKey,
    ): int {
        $modelClass = $node->purgeModel;

        if ($modelClass === null) {
            throw new RuntimeException(
                "Tenant table [{$node->table}] uses model-observed purge without a model class. Register its purge model before retrying.",
            );
        }

        $model = new $modelClass;
        $query = $model->newQuery()
            ->where('tenant_id', $tenantKey);
        $query->getQuery()
            ->orderBy($model->getQualifiedKeyName())
            ->limit($this->chunkSize());
        $models = $query->getModels();
        $deleted = 0;

        foreach ($models as $candidate) {
            if (! $candidate->forceDelete()) {
                $modelClass = $candidate::class;

                throw new RuntimeException(
                    "Deletion of model [{$modelClass}] from tenant table [{$node->table}] was cancelled. Repair its deleting listener or select a raw purge policy before retrying.",
                );
            }

            ++$deleted;
        }

        return $deleted;
    }

    /**
     * Commit the durable purge fact and delete the tenant root.
     */
    protected function finalizePurge(
        Tenant $tenant,
        TenantPurgeRecord $record,
        string $rootTable,
    ): PurgeDeliveryResult {
        $connection = $tenant->getConnection();
        $cacheKeys = $this->repository->cacheKeysFor($tenant);
        $newlyCompleted = false;

        $result = $connection->transaction(function () use (
            $tenant,
            $record,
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
                return $this->completedResult($tenant->getTenantKey(), $record->id)
                    ?? throw TenantDataOperationException::purgeStateMissing($tenant->getTenantKey(), $record->id);
            }

            $tableStats = $record->table_stats;
            $tableStats[$rootTable] = ($tableStats[$rootTable] ?? 0) + 1;
            $record->table_stats = $tableStats;
            $record->completed_at = CarbonImmutable::now();
            ModelPersistence::save($record);

            $deleted = $connection->table($rootTable)
                ->where($tenant->getKeyName(), $tenant->getTenantKey())
                ->delete();

            if ($deleted !== 1) {
                throw TenantDataOperationException::purgeStateMissing(
                    $tenant->getTenantKey(),
                    $record->id,
                );
            }

            $newlyCompleted = true;

            return new PurgeDeliveryResult(
                completed: true,
                initialStageCompleted: true,
            );
        });

        $cacheFailure = null;
        try {
            $this->repository->forgetMany($cacheKeys);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }
            $cacheFailure = $exception;
        }

        if (
            $newlyCompleted
            && $this->events->hasListeners(TenantPurged::class)
        ) {
            try {
                $this->events->dispatch(new TenantPurged(
                    $tenant->getTenantKey(),
                    $record->id,
                    $record->table_stats,
                ));
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    throw $throwable;
                }

                $this->exceptions->report($throwable);
            }
        }

        if ($cacheFailure !== null) {
            throw $cacheFailure;
        }

        return $result;
    }

    /**
     * Keep each cleanup checkpoint on the fenced shell across replacement commands.
     *
     * @param 'cleaner_progress'|'discarded_participants' $field
     * @param array<array-key, array<string, mixed>|true> $progress
     */
    private function saveDiscardProgress(Tenant $tenant, string $field, array $progress): void
    {
        $tenant->getConnection()->transaction(function () use ($tenant, $field, $progress): void {
            $locked = $this->lockDiscardingShell($tenant);
            if ($locked === null) {
                throw TenantImportException::staleShellChanged($tenant->getTenantKey());
            }

            // @phpstan-ignore arrayUnpacking.nonIterable (a shell with datasets or cleaners to discard has a finalization record)
            $locked->import_finalization = [...$locked->import_finalization, $field => $progress];
            $locked->withLifecycleMutation(static fn () => $locked::withoutTimestamps(
                static fn () => ModelPersistence::save($locked),
            ));
        });
    }

    /**
     * Recheck the discard fence after external work and before root deletion.
     */
    private function lockDiscardingShell(Tenant $tenant): ?Tenant
    {
        /** @var null|Tenant $locked */
        $locked = $tenant->newQuery()->whereKey($tenant->getTenantKey())->lockForUpdate()->first();
        if ($locked !== null && (! $locked->isDiscardingImportShell() || $locked->imported_manifest_hash !== $tenant->imported_manifest_hash)) {
            throw TenantImportException::staleShellChanged($tenant->getTenantKey());
        }

        return $locked;
    }

    /**
     * Delete a stale import shell without writing a purge audit fact.
     */
    protected function finalizeDiscard(
        Tenant $tenant,
        string $rootTable,
    ): PurgeDeliveryResult {
        $cacheKeys = $this->repository->cacheKeysFor($tenant);
        $tenant->getConnection()->transaction(
            function () use ($tenant, $rootTable): void {
                if ($this->lockDiscardingShell($tenant) === null) {
                    return;
                }

                $tenant->getConnection()
                    ->table($rootTable)
                    ->where(
                        $tenant->getKeyName(),
                        $tenant->getTenantKey(),
                    )
                    ->delete();
            },
        );

        $this->repository->forgetMany($cacheKeys);

        return new PurgeDeliveryResult(
            completed: true,
            initialStageCompleted: true,
        );
    }

    /**
     * Clear the tenant snapshot before acknowledging an already-completed purge.
     */
    public function resumeCompletedPurge(string $tenantKey, string $operationUuid): ?PurgeDeliveryResult
    {
        $result = $this->completedResult($tenantKey, $operationUuid);
        if ($result !== null) {
            $this->repository->forgetMany([$this->repository->tenantCacheKey($tenantKey)]);
        }

        return $result;
    }

    /**
     * Find the tenant root without scoped application queries.
     */
    protected function findTenant(string $tenantKey): ?Tenant
    {
        return $this->tenantModel()->newQuery()->requireWriter()
            ->whereKey($tenantKey)
            ->first();
    }

    /**
     * Create the configured tenant model.
     */
    protected function tenantModel(): Tenant
    {
        /** @var class-string<Tenant> $class */
        $class = $this->config->string('tenancy.tenant_model');

        return new $class;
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
