<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Import;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\UniqueConstraintViolationException;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Cache\TenantAccessCache;
use Hypervel\Tenancy\Contracts\TenantTableTransformer;
use Hypervel\Tenancy\Database\Archive\TenantArchiveGroup;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObject;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectHeader;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectReader;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\Archive\TenantArchiveRowCodec;
use Hypervel\Tenancy\Database\Archive\TenantArchiveSchemaFingerprint;
use Hypervel\Tenancy\Database\Archive\TenantArchiveSQLiteNumbers;
use Hypervel\Tenancy\Database\Archive\TenantDomainTransformer;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Database\Graph\TenantGlobalMorph;
use Hypervel\Tenancy\Database\Graph\TenantGlobalReference;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Enums\TenantImportStage;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantImported;
use Hypervel\Tenancy\Events\TenantImporting;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Support\ModelPersistence;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use LogicException;
use Throwable;

use function array_all;
use function array_any;
use function array_column;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_unique;
use function array_values;
use function count;
use function hash_equals;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function iterator_to_array;
use function json_encode;
use function sort;

class TenantImporter
{
    /**
     * Create the tenant importer.
     */
    public function __construct(
        protected Repository $config,
        protected Container $container,
        protected DataOperationPreflight $preflight,
        protected TenantArchiveSchemaFingerprint $fingerprint,
        protected TenantArchiveRowCodec $codec,
        protected TenantArchiveObjectReader $reader,
        protected TenantPurger $purger,
        protected TenancyManager $tenancy,
        protected TenantRepository $repository,
        protected TenantAccessCache $accessCache,
        protected Dispatcher $events,
        protected ExceptionHandler $exceptions,
    ) {
    }

    /**
     * Validate an import before its tenant lease is acquired.
     */
    public function preflightImport(
        string $diskName,
        TenantArchivePath $path,
    ): TenantArchiveManifest {
        return $this->tenancy->withoutTenantScope(function () use (
            $diskName,
            $path,
        ): TenantArchiveManifest {
            $manifest = $this->readManifest($diskName, $path);
            $nodes = $this->preflight->validateForImport();
            $this->ensureSchemaMatches($manifest, $nodes);

            return $manifest;
        });
    }

    /**
     * Require the committed manifest to retain its exact identity.
     */
    public function requireManifest(
        string $tenantKey,
        string $manifestHash,
        string $diskName,
        TenantArchivePath $path,
    ): TenantArchiveManifest {
        $manifest = $this->readManifest($diskName, $path);

        if (
            $manifest->tenantKey !== $tenantKey
            || ! hash_equals($manifestHash, $manifest->hash())
        ) {
            throw TenantImportException::invalidArchive(
                'manifest.json changed after this import was dispatched',
            );
        }

        return $manifest;
    }

    /**
     * Run one bounded tenant-import delivery.
     */
    public function import(
        string $tenantKey,
        string $operationUuid,
        string $manifestHash,
        string $diskName,
        TenantArchivePath $path,
        TenantImportCursor $cursor,
    ): ImportDeliveryResult {
        return $this->tenancy->withoutTenantScope(
            fn (): ImportDeliveryResult => $this->run(
                tenantKey: $tenantKey,
                operationUuid: $operationUuid,
                manifestHash: $manifestHash,
                diskName: $diskName,
                path: $path,
                cursor: $cursor,
            ),
        );
    }

    /**
     * Determine whether the exact import completed before its lease was lost.
     */
    public function completedImport(
        string $tenantKey,
        string $manifestHash,
    ): bool {
        $tenant = $this->findTenant($tenantKey);

        return $tenant !== null
            && $tenant->getTenantStatus() !== TenantStatus::Provisioning
            && $tenant->activated_at !== null
            && $tenant->imported_manifest_hash === $manifestHash;
    }

    /**
     * Execute one import delivery without tenant scoping.
     */
    protected function run(
        string $tenantKey,
        string $operationUuid,
        string $manifestHash,
        string $diskName,
        TenantArchivePath $path,
        TenantImportCursor $cursor,
    ): ImportDeliveryResult {
        $disk = $this->preflight->exportDisk($diskName);
        $manifest = $this->requireManifest(
            $tenantKey,
            $manifestHash,
            $diskName,
            $path,
        );
        $nodes = $this->preflight->validateForImport();
        $this->ensureSchemaMatches($manifest, $nodes);

        return match ($cursor->stage) {
            TenantImportStage::Preflight => $this->preflightDelivery(
                $disk,
                $path,
                $manifest,
                $nodes,
                $cursor,
            ),
            TenantImportStage::Prepare => $this->prepareDelivery(
                $disk,
                $path,
                $manifest,
                $manifestHash,
                $nodes,
            ),
            TenantImportStage::Discard => $this->discardDelivery(
                $tenantKey,
                $operationUuid,
                $cursor,
            ),
            TenantImportStage::Insert => $this->insertDelivery(
                $disk,
                $path,
                $manifest,
                $nodes,
                $cursor,
            ),
            TenantImportStage::Restore => $this->restoreDelivery(
                $disk,
                $path,
                $manifest,
                $nodes,
                $cursor,
            ),
            TenantImportStage::Finalize => $this->finalizeDelivery(
                $manifest,
                $manifestHash,
                $cursor,
            ),
        };
    }

    /**
     * Run one bounded read-only import preflight delivery.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function preflightDelivery(
        Filesystem $disk,
        TenantArchivePath $path,
        TenantArchiveManifest $manifest,
        array $nodes,
        TenantImportCursor $cursor,
    ): ImportDeliveryResult {
        $groups = $this->preflightGroups($manifest, $nodes);
        $remainingObjects = $this->objectBudget();
        $index = $cursor->index;
        $nextObject = $cursor->nextObject;
        $seenPlatformDomainKeys = $cursor->seenPlatformDomainKeys;
        $projectedPrimaryRoleSlots = $cursor->projectedPrimaryRoleSlots;
        $previous = null;

        while (isset($groups[$index])) {
            $group = $groups[$index];

            if ($group['object_count'] === 0) {
                ++$index;
                $nextObject = 1;

                continue;
            }

            $previous = $this->readObject(
                disk: $disk,
                path: $path,
                manifest: $manifest,
                group: $group['group'],
                groupIdentity: $group['identity'],
                sequence: $nextObject,
                objectCount: $group['object_count'],
                totalRows: $group['row_count'],
                callback: function (
                    TenantArchiveObjectHeader $_header,
                    mixed $stream,
                    string $objectPath,
                ) use (
                    $group,
                    $manifest,
                    &$seenPlatformDomainKeys,
                    &$projectedPrimaryRoleSlots,
                ): void {
                    match ($group['kind']) {
                        'root' => $this->preflightRoot(
                            $this->rows($stream, $objectPath),
                            $group['node'],
                            $manifest,
                        ),
                        'domains' => $this->preflightDomains(
                            $this->rows($stream, $objectPath),
                            $group['node'],
                            $manifest,
                            $seenPlatformDomainKeys,
                            $projectedPrimaryRoleSlots,
                        ),
                        'reference' => $this->preflightReference(
                            $this->rows($stream, $objectPath),
                            $group['node'],
                            $group['reference'],
                        ),
                        'morph' => $this->preflightMorph(
                            $this->rows($stream, $objectPath),
                            $group['node'],
                            $group['morph'],
                        ),
                        default => throw new LogicException(
                            'Unknown tenant import preflight group.',
                        ),
                    };
                },
                previous: $previous,
            );

            if ($nextObject === $group['object_count']) {
                ++$index;
                $nextObject = 1;
                $previous = null;
            } else {
                ++$nextObject;
            }

            if (--$remainingObjects === 0) {
                return new ImportDeliveryResult(false, new TenantImportCursor(
                    stage: TenantImportStage::Preflight,
                    index: $index,
                    nextObject: $nextObject,
                    seenPlatformDomainKeys: $seenPlatformDomainKeys,
                    projectedPrimaryRoleSlots: $projectedPrimaryRoleSlots,
                ));
            }
        }

        if ($this->events->hasListeners(TenantImporting::class)) {
            $this->events->dispatch(new TenantImporting($manifest));
        }

        return new ImportDeliveryResult(false, new TenantImportCursor(
            stage: TenantImportStage::Prepare,
        ));
    }

    /**
     * Create, resume, or replace the import shell.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function prepareDelivery(
        Filesystem $disk,
        TenantArchivePath $path,
        TenantArchiveManifest $manifest,
        string $manifestHash,
        array $nodes,
    ): ImportDeliveryResult {
        $node = $this->rootNode($nodes, $manifest);
        $entry = $manifest->tableOrFail($node->table);
        $archiveRow = null;

        $this->readObject(
            disk: $disk,
            path: $path,
            manifest: $manifest,
            group: TenantArchiveGroup::table($node->table),
            groupIdentity: $manifest->tableGroupIdentityOrFail(
                $node->table,
            ),
            sequence: 1,
            objectCount: $entry['object_count'],
            totalRows: $entry['row_count'],
            callback: function (
                TenantArchiveObjectHeader $_header,
                mixed $stream,
                string $objectPath,
            ) use (&$archiveRow): void {
                $rows = $this->rows($stream, $objectPath);

                if (count($rows) !== 1) {
                    throw TenantImportException::invalidArchive(
                        'the tenant root object must contain exactly one row',
                    );
                }

                $archiveRow = $rows[0];
            },
        );

        if ($archiveRow === null) {
            throw TenantImportException::invalidArchive(
                'the tenant root object is empty',
            );
        }

        $this->ensureRowIsOwned($node, $archiveRow, $manifest->tenantKey);
        $this->ensureRootSlugIsValid($archiveRow, $manifest->tenantKey);
        $transformed = $this->transformForImport($node, $archiveRow)
            ?? throw new LogicException('The tenant root row cannot be skipped on import.');
        $databaseRow = $this->databaseValues(
            $node,
            $transformed['canonical'],
        );
        $databaseRow['status'] = TenantStatus::Provisioning->value;
        $databaseRow['archived_at'] = null;
        $databaseRow['purge_eligible_at'] = null;
        $databaseRow['purge_started_at'] = null;
        $databaseRow['imported_manifest_hash'] = $manifestHash;

        try {
            $next = $this->connection()->transaction(function () use (
                $manifest,
                $manifestHash,
                $databaseRow,
            ): TenantImportCursor {
                $tenant = $this->findTenant(
                    $manifest->tenantKey,
                    lock: true,
                );

                if ($tenant !== null) {
                    if (
                        $tenant->getTenantStatus()
                            === TenantStatus::Provisioning
                        && $tenant->imported_manifest_hash
                            === $manifestHash
                    ) {
                        return new TenantImportCursor(
                            stage: TenantImportStage::Insert,
                        );
                    }

                    if (
                        ($tenant->getTenantStatus() === TenantStatus::Provisioning || $tenant->isDiscardingImportShell())
                        && $tenant->imported_manifest_hash !== null
                    ) {
                        return new TenantImportCursor(
                            stage: TenantImportStage::Discard,
                            expectedStaleManifestHash: $tenant->imported_manifest_hash,
                        );
                    }

                    throw TenantImportException::targetExists(
                        $manifest->tenantKey,
                    );
                }

                $tenant = $this->tenantModel();
                // Keep every archive timestamp dirty so Eloquent does not
                // replace it with the destination's current time.
                $tenant->setRawAttributes($databaseRow, false);
                $tenant->withLifecycleMutation(
                    static function () use ($tenant): void {
                        ModelPersistence::save($tenant);
                    },
                );

                return new TenantImportCursor(
                    stage: TenantImportStage::Insert,
                );
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->isSlugConflict($exception)) {
                throw $exception;
            }

            throw TenantImportException::slugConflict(
                (string) $archiveRow['slug'],
            );
        }

        return new ImportDeliveryResult(false, $next);
    }

    /**
     * Run one bounded stale-shell cleanup delivery.
     */
    protected function discardDelivery(
        string $tenantKey,
        string $operationUuid,
        TenantImportCursor $cursor,
    ): ImportDeliveryResult {
        if ($cursor->expectedStaleManifestHash === null) {
            throw TenantImportException::invalidArchive(
                'the stale-shell discard cursor has no manifest hash',
            );
        }

        $result = $this->purger->discardImportShell(
            tenantKey: $tenantKey,
            operationUuid: $operationUuid,
            expectedStaleManifestHash: $cursor->expectedStaleManifestHash,
            initial: $cursor->discardInitial,
        );

        if ($result->completed) {
            return new ImportDeliveryResult(false, new TenantImportCursor(
                stage: TenantImportStage::Prepare,
            ));
        }

        return new ImportDeliveryResult(false, new TenantImportCursor(
            stage: TenantImportStage::Discard,
            expectedStaleManifestHash: $cursor->expectedStaleManifestHash,
            discardInitial: false,
        ));
    }

    /**
     * Insert or verify one bounded set of archive objects.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function insertDelivery(
        Filesystem $disk,
        TenantArchivePath $path,
        TenantArchiveManifest $manifest,
        array $nodes,
        TenantImportCursor $cursor,
    ): ImportDeliveryResult {
        $nodes = $this->exportedNodes($nodes);
        $remainingObjects = $this->objectBudget();
        $index = $cursor->index;
        $nextObject = $cursor->nextObject;
        $skippedRows = $cursor->skippedRows;
        $previous = null;

        while (isset($nodes[$index])) {
            $node = $nodes[$index];
            $entry = $manifest->tableOrFail($node->table);

            if ($entry['object_count'] === 0) {
                ++$index;
                $nextObject = 1;

                continue;
            }

            $previous = $this->readObject(
                disk: $disk,
                path: $path,
                manifest: $manifest,
                group: TenantArchiveGroup::table($node->table),
                groupIdentity: $manifest->tableGroupIdentityOrFail(
                    $node->table,
                ),
                sequence: $nextObject,
                objectCount: $entry['object_count'],
                totalRows: $entry['row_count'],
                callback: function (
                    TenantArchiveObjectHeader $_header,
                    mixed $stream,
                    string $objectPath,
                ) use ($node, $manifest, &$skippedRows): void {
                    [$keys, $accessKeys, $skipped] = $this->connection()->transaction(
                        fn (): array => $this->insertObject(
                            $node,
                            $manifest->tenantKey,
                            $this->rows($stream, $objectPath),
                        ),
                    );

                    if ($skipped > 0) {
                        $skippedRows[$node->table] = ($skippedRows[$node->table] ?? 0) + $skipped;
                    }

                    if ($keys !== []) {
                        $this->repository->forgetMany($keys);
                    }

                    if ($accessKeys !== []) {
                        $this->accessCache->forget($accessKeys);
                    }
                },
                previous: $previous,
            );

            if ($nextObject === $entry['object_count']) {
                ++$index;
                $nextObject = 1;
                $previous = null;
            } else {
                ++$nextObject;
            }

            if (--$remainingObjects === 0) {
                return new ImportDeliveryResult(false, new TenantImportCursor(
                    stage: TenantImportStage::Insert,
                    index: $index,
                    nextObject: $nextObject,
                    skippedRows: $skippedRows,
                ));
            }
        }

        return new ImportDeliveryResult(false, new TenantImportCursor(
            stage: TenantImportStage::Restore,
            skippedRows: $skippedRows,
        ));
    }

    /**
     * Restore one bounded set of deferred-reference objects.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function restoreDelivery(
        Filesystem $disk,
        TenantArchivePath $path,
        TenantArchiveManifest $manifest,
        array $nodes,
        TenantImportCursor $cursor,
    ): ImportDeliveryResult {
        $nodes = $this->exportedNodes($nodes);
        $remainingObjects = $this->objectBudget();
        $index = $cursor->index;
        $nextObject = $cursor->nextObject;
        $previous = null;

        while (isset($nodes[$index])) {
            $node = $nodes[$index];
            $entry = $manifest->tableOrFail($node->table);

            if (
                $node->deferredColumns() === []
                || $entry['object_count'] === 0
            ) {
                ++$index;
                $nextObject = 1;

                continue;
            }

            $previous = $this->readObject(
                disk: $disk,
                path: $path,
                manifest: $manifest,
                group: TenantArchiveGroup::table($node->table),
                groupIdentity: $manifest->tableGroupIdentityOrFail(
                    $node->table,
                ),
                sequence: $nextObject,
                objectCount: $entry['object_count'],
                totalRows: $entry['row_count'],
                callback: function (
                    TenantArchiveObjectHeader $_header,
                    mixed $stream,
                    string $objectPath,
                ) use ($node, $manifest): void {
                    $this->connection()->transaction(
                        function () use (
                            $node,
                            $manifest,
                            $stream,
                            $objectPath,
                        ): void {
                            $this->restoreObject(
                                $node,
                                $manifest->tenantKey,
                                $this->rows($stream, $objectPath),
                            );
                        },
                    );
                },
                previous: $previous,
            );

            if ($nextObject === $entry['object_count']) {
                ++$index;
                $nextObject = 1;
                $previous = null;
            } else {
                ++$nextObject;
            }

            if (--$remainingObjects === 0) {
                return new ImportDeliveryResult(false, new TenantImportCursor(
                    stage: TenantImportStage::Restore,
                    index: $index,
                    nextObject: $nextObject,
                    skippedRows: $cursor->skippedRows,
                ));
            }
        }

        return new ImportDeliveryResult(false, new TenantImportCursor(
            stage: TenantImportStage::Finalize,
            skippedRows: $cursor->skippedRows,
        ));
    }

    /**
     * Commit the imported tenant's terminal lifecycle fact.
     */
    protected function finalizeDelivery(
        TenantArchiveManifest $manifest,
        string $manifestHash,
        TenantImportCursor $cursor,
    ): ImportDeliveryResult {
        $invalidators = $this->preflight->cacheInvalidators();

        if ($invalidators !== []) {
            $tenant = $this->findTenant($manifest->tenantKey);

            if (
                $tenant !== null
                && $tenant->getTenantStatus() === TenantStatus::Provisioning
                && $tenant->imported_manifest_hash === $manifestHash
            ) {
                foreach ($invalidators as $invalidator) {
                    $invalidator->invalidateTenantCache($manifest->tenantKey);
                }
            }
        }

        $alreadyFinalized = $this->connection()->transaction(function () use (
            $manifest,
            $manifestHash,
        ): bool {
            $tenant = $this->findTenant($manifest->tenantKey, lock: true);

            if (
                $tenant !== null
                && $tenant->getTenantStatus() !== TenantStatus::Provisioning
                && $tenant->activated_at !== null
                && $tenant->imported_manifest_hash === $manifestHash
            ) {
                return true;
            }

            if (
                $tenant === null
                || $tenant->getTenantStatus()
                    !== TenantStatus::Provisioning
                || $tenant->imported_manifest_hash !== $manifestHash
            ) {
                throw TenantImportException::staleShellChanged(
                    $manifest->tenantKey,
                );
            }

            $tenant->withLifecycleMutation(
                static function () use ($tenant): void {
                    $tenant->status = TenantStatus::Active;
                    $tenant->activated_at = CarbonImmutable::now()->ceilSecond();
                    $tenant->archived_at = null;
                    $tenant->purge_eligible_at = null;
                    // Finalization owns only lifecycle state; the source
                    // root timestamps remain archive-owned.
                    $tenant::withoutTimestamps(
                        static function () use ($tenant): void {
                            ModelPersistence::save($tenant);
                        },
                    );
                },
            );

            return false;
        });

        if (! $alreadyFinalized && $this->events->hasListeners(TenantImported::class)) {
            try {
                $this->events->dispatch(new TenantImported($manifest, $cursor->skippedRows));
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    throw $throwable;
                }

                $this->exceptions->report($throwable);
            }
        }

        return new ImportDeliveryResult(true, $cursor);
    }

    /**
     * Validate the root row and target state before any shell is created.
     *
     * @param list<array<string, mixed>> $rows
     */
    protected function preflightRoot(
        array $rows,
        TenantTableNode $node,
        TenantArchiveManifest $manifest,
    ): void {
        if (count($rows) !== 1) {
            throw TenantImportException::invalidArchive(
                'the tenant root object must contain exactly one row',
            );
        }

        $row = $rows[0];
        $this->ensureRowIsOwned($node, $row, $manifest->tenantKey);
        $this->ensureRootSlugIsValid($row, $manifest->tenantKey);
        $this->transformForImport($node, $row);
        $tenant = $this->findTenant($manifest->tenantKey);

        if (
            $tenant !== null
            && ! $tenant->isDiscardingImportShell()
            && (
                $tenant->getTenantStatus() !== TenantStatus::Provisioning
                || $tenant->imported_manifest_hash === null
            )
        ) {
            throw TenantImportException::targetExists(
                $manifest->tenantKey,
            );
        }
    }

    /**
     * Validate imported platform-domain projections.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $seenPlatformDomainKeys
     * @param list<string> $projectedPrimaryRoleSlots
     */
    protected function preflightDomains(
        array $rows,
        TenantTableNode $node,
        TenantArchiveManifest $manifest,
        array &$seenPlatformDomainKeys,
        array &$projectedPrimaryRoleSlots,
    ): void {
        $transformer = $this->transformer($node);

        if (! $transformer instanceof TenantDomainTransformer) {
            throw MisconfigurationException::because(
                "tenant domain table [{$node->table}] must use [" . TenantDomainTransformer::class . '] for portable import.',
            );
        }

        foreach ($rows as $row) {
            $this->ensureRowIsOwned($node, $row, $manifest->tenantKey);
            $surface = $transformer->platformSurface($row);

            if ($surface === null) {
                $transformer->customDomain($row);

                continue;
            }

            if (in_array(
                $surface['key'],
                $seenPlatformDomainKeys,
                true,
            )) {
                throw TenantImportException::invalidArchive(
                    "platform domain [{$surface['key']}] appears more than once for the imported tenant",
                );
            }

            $seenPlatformDomainKeys[] = $surface['key'];
            sort($seenPlatformDomainKeys);

            if (! $surface['primary']) {
                continue;
            }

            if (in_array(
                $surface['role'],
                $projectedPrimaryRoleSlots,
                true,
            )) {
                throw TenantImportException::invalidArchive(
                    "platform domains project more than one primary into role [{$surface['role']}]",
                );
            }

            $projectedPrimaryRoleSlots[] = $surface['role'];
            sort($projectedPrimaryRoleSlots);
        }
    }

    /**
     * Validate one global-reference ledger object.
     *
     * @param list<array<string, mixed>> $rows
     */
    protected function preflightReference(
        array $rows,
        TenantTableNode $node,
        TenantGlobalReference $reference,
    ): void {
        $this->ensureDependencyRowsMatch(
            node: $node,
            table: $reference->foreignTable,
            identityColumns: $reference->targetIdentityColumns,
            compatibilityColumns: $reference->targetCompatibilityColumns,
            rows: $rows,
            label: $reference->label(),
        );
    }

    /**
     * Validate one global-morph ledger object.
     *
     * @param list<array<string, mixed>> $rows
     */
    protected function preflightMorph(
        array $rows,
        TenantTableNode $node,
        TenantGlobalMorph $morph,
    ): void {
        $this->ensureDependencyRowsMatch(
            node: $node,
            table: $morph->targetTable,
            identityColumns: [
                $morph->targetKey => $morph->targetKeyMetadata,
            ],
            compatibilityColumns: $morph->targetCompatibilityColumns,
            rows: $rows,
            label: $morph->label(),
        );
    }

    /**
     * Verify a bounded dependency-ledger batch against destination globals.
     *
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool}> $identityColumns
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool}> $compatibilityColumns
     * @param list<array<string, mixed>> $rows
     */
    protected function ensureDependencyRowsMatch(
        TenantTableNode $node,
        string $table,
        array $identityColumns,
        array $compatibilityColumns,
        array $rows,
        string $label,
    ): void {
        $identityNames = array_keys($identityColumns);
        sort($identityNames);
        $compatibilityNames = array_keys($compatibilityColumns);
        sort($compatibilityNames);
        $facts = [];
        $databaseIdentities = [];

        foreach ($rows as $row) {
            // TenantArchiveObjectWriter name-sorts every top-level archive
            // row key, so package-produced facts spell compatibility first.
            if (array_keys($row) !== ['compatibility', 'identity']) {
                throw TenantImportException::invalidArchive(
                    "dependency ledger [{$label}] has an invalid row shape",
                );
            }

            $identity = $row['identity'];
            $compatibility = $row['compatibility'];

            if (
                ! is_array($identity)
                || array_is_list($identity)
                || array_keys($identity) !== $identityNames
                || (
                    $compatibilityNames === []
                    && $compatibility !== null
                )
                || (
                    $compatibilityNames !== []
                    && (
                        ! is_array($compatibility)
                        || array_is_list($compatibility)
                        || array_keys($compatibility)
                            !== $compatibilityNames
                    )
                )
            ) {
                throw TenantImportException::invalidArchive(
                    "dependency ledger [{$label}] has invalid identity or compatibility fields",
                );
            }

            $databaseIdentities[] = $this->codec->importColumnBindings(
                $node->driver,
                $identityColumns,
                $identity,
                "{$label} identity",
            );
            $facts[] = [
                'identity' => $identity,
                'compatibility' => $compatibility,
            ];
        }

        if ($facts === []) {
            return;
        }

        $columns = array_values(array_unique([
            ...$identityNames,
            ...$compatibilityNames,
        ]));
        $query = $this->connection()->table($table)->useWritePdo()->select($columns);
        $this->whereIdentities(
            $query,
            $identityNames,
            $databaseIdentities,
        );
        $found = [];

        foreach ($query->get() as $row) {
            $databaseRow = (array) $row;
            $identity = $this->codec->exportColumns(
                $node->driver,
                $identityColumns,
                array_intersect_key($databaseRow, $identityColumns),
                "{$label} identity",
            );
            $found[$this->codec->columnsIdentity(
                $node->driver,
                $identityColumns,
                $identity,
                "{$label} identity",
            )] = $databaseRow;
        }

        $compatibilityRows = [];
        if ($node->driver === 'sqlite' && $compatibilityColumns !== []) {
            $compatibilityRows = TenantArchiveSQLiteNumbers::project(
                $this->connection(),
                $this->codec,
                $compatibilityColumns,
                array_column($facts, 'compatibility'),
                "{$label} compatibility",
            );
        }

        foreach ($facts as $index => $fact) {
            $key = $this->codec->columnsIdentity(
                $node->driver,
                $identityColumns,
                $fact['identity'],
                "{$label} identity",
            );
            $databaseRow = $found[$key] ?? null;
            $encodedIdentity = json_encode(
                $fact['identity'],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
            );

            if ($databaseRow === null) {
                throw TenantDataOperationException::missingGlobalDependencyTarget(
                    $label,
                    $encodedIdentity,
                );
            }

            if ($compatibilityColumns === []) {
                continue;
            }

            $actual = $this->codec->exportColumns(
                $node->driver,
                $compatibilityColumns,
                array_intersect_key(
                    $databaseRow,
                    $compatibilityColumns,
                ),
                "{$label} compatibility",
            );

            if (! $this->codec->matchesColumns(
                $node->driver,
                $compatibilityColumns,
                $compatibilityRows[$index] ?? $fact['compatibility'],
                $actual,
                "{$label} compatibility",
            )) {
                throw TenantImportException::invalidArchive(
                    "destination dependency [{$label}] target [{$encodedIdentity}] has incompatible values",
                );
            }
        }
    }

    /**
     * Insert missing rows and verify rows already committed by a prior delivery.
     *
     * @param list<array<string, mixed>> $archiveRows
     * @return array{list<string>, list<string>, int} repository cache keys, access-cache keys, and skipped row count
     */
    protected function insertObject(
        TenantTableNode $node,
        string $tenantKey,
        array $archiveRows,
    ): array {
        $prepared = [];
        $skipped = 0;

        foreach ($archiveRows as $archiveRow) {
            $this->ensureRowIsOwned($node, $archiveRow, $tenantKey);
            $transformed = $this->transformForImport(
                $node,
                $archiveRow,
            );

            if ($transformed === null) {
                ++$skipped;

                continue;
            }

            $transformed['identity'] = $this->codec->portableKeyIdentity($node, $transformed['canonical']);
            $prepared[] = $transformed;
        }

        $existing = $this->existingRows($node, $tenantKey, $prepared);
        $inserts = [];
        $cacheKeys = [];
        $accessKeys = [];
        $isDomainTable = $node->table === $this->domainTable();
        $accessInvalidator = $this->accessCache->tableInvalidator($node->table);
        $isRootTable = $node->table === $this->rootTable();
        $deferred = $node->deferredColumns();

        $comparisons = [];
        if ($node->driver === 'sqlite' && $existing !== []) {
            foreach ($prepared as $index => $row) {
                if (isset($existing[$row['identity']])) {
                    $comparisons[$index] = array_diff_key($row['canonical'], array_flip($row['destination_owned']));
                }
            }
            $comparisons = TenantArchiveSQLiteNumbers::project($this->connection(), $this->codec, $node->columns, $comparisons, $node->table);
        }

        foreach ($prepared as $index => $row) {
            $actual = $existing[$row['identity']] ?? null;

            if ($isDomainTable) {
                $cacheKeys[] = $this->repository->domainCacheKey(
                    (string) $row['canonical']['domain'],
                );
                $cacheKeys[] = $this->repository->primaryHostnameCacheKey(
                    $tenantKey,
                    (string) $row['canonical']['type'],
                );
            }

            // Bulk inserts bypass observers, so evict cached access decisions for restored and replayed rows.
            if ($accessInvalidator !== null) {
                $accessKey = ($accessInvalidator['cacheKey'])($tenantKey, $row['canonical']);

                if ($accessKey !== null) {
                    $accessKeys[] = $accessKey;
                }
            }

            $row['canonical'] = $comparisons[$index] ?? $row['canonical'];

            // Restore writes all deferred columns together. A replay may see the
            // initial nulls or the exact values already restored from this archive.
            if ($actual === null || array_all($deferred, static fn (string $column): bool => $actual[$column] === null)) {
                foreach ($deferred as $column) {
                    $row['canonical'][$column] = null;
                }
            }

            if ($actual !== null) {
                $this->ensureRowMatches($node, $row, $actual);

                continue;
            }

            if ($isRootTable) {
                throw TenantImportException::staleShellChanged(
                    $tenantKey,
                );
            }

            $row['transformer']?->ensureDestinationStateIsValid(
                $row['archive'],
                $row['canonical'],
            );
            $inserts[] = $this->codec->importColumnBindings(
                $node->driver,
                $node->columns,
                $row['canonical'],
                $node->table,
            );
        }

        if ($inserts !== []) {
            $this->connection()->table($node->table)->insert($inserts);
        }

        return [$cacheKeys, $accessKeys, $skipped];
    }

    /**
     * Restore deferred references for one verified archive object.
     *
     * @param list<array<string, mixed>> $archiveRows
     */
    protected function restoreObject(
        TenantTableNode $node,
        string $tenantKey,
        array $archiveRows,
    ): void {
        $deferredColumns = $node->deferredColumns();
        $deferredMetadata = array_intersect_key(
            $node->columns,
            array_flip($deferredColumns),
        );

        foreach ($archiveRows as $archiveRow) {
            $this->ensureRowIsOwned($node, $archiveRow, $tenantKey);
            $transformed = $this->transformForImport(
                $node,
                $archiveRow,
            );

            if ($transformed === null) {
                continue;
            }

            $values = array_intersect_key(
                $transformed['canonical'],
                $deferredMetadata,
            );

            if (array_all(
                $values,
                static fn (mixed $value): bool => $value === null,
            )) {
                continue;
            }

            $this->ensureDeferredTargetsExist(
                $node,
                $tenantKey,
                $transformed['canonical'],
            );
            $databaseValues = $this->codec->importColumnBindings(
                $node->driver,
                $deferredMetadata,
                $values,
                "{$node->table} deferred references",
            );
            $query = $this->connection()->table($node->table);
            $this->constrainTenant(
                $query,
                $node->table,
                $tenantKey,
            );
            $this->wherePortableKey(
                $query,
                $node,
                $transformed['canonical'],
            );
            $query->update($databaseValues);
        }
    }

    /**
     * Ensure every non-null deferred reference resolves inside the tenant.
     *
     * @param array<string, mixed> $canonicalRow
     */
    protected function ensureDeferredTargetsExist(
        TenantTableNode $node,
        string $tenantKey,
        array $canonicalRow,
    ): void {
        $globalTargets = array_column($node->globalReferences, 'foreignTable');

        foreach ($node->deferredReferences as $columns) {
            $foreignKeys = array_values(array_filter(
                $node->foreignKeys,
                function (array $foreignKey) use (
                    $node,
                    $columns,
                    $globalTargets,
                ): bool {
                    if (in_array($foreignKey['foreign_table'], $globalTargets, true)) {
                        return false;
                    }

                    $nullable = array_values(array_filter(
                        $foreignKey['columns'],
                        static fn (string $column): bool => $column !== 'tenant_id'
                            && ($node->columns[$column]['nullable']
                                ?? false),
                    ));
                    sort($nullable);

                    return $nullable === $columns;
                },
            ));

            if ($foreignKeys === []) {
                throw MisconfigurationException::because(
                    "deferred reference [{$node->table}."
                    . implode(', ', $columns)
                    . '] has no matching foreign key.',
                );
            }

            foreach ($foreignKeys as $foreignKey) {
                $values = array_intersect_key(
                    $canonicalRow,
                    array_flip($foreignKey['columns']),
                );

                if (array_any(
                    $values,
                    static fn (mixed $value): bool => $value === null,
                )) {
                    continue;
                }

                $sourceMetadata = array_intersect_key(
                    $node->columns,
                    array_flip($foreignKey['columns']),
                );
                $databaseValues = $this->codec->importColumnBindings(
                    $node->driver,
                    $sourceMetadata,
                    $values,
                    "{$node->table} deferred reference",
                );
                $query = $this->connection()->table(
                    $foreignKey['foreign_table'],
                );
                $this->constrainTenant(
                    $query,
                    $foreignKey['foreign_table'],
                    $tenantKey,
                );

                foreach (
                    $foreignKey['columns'] as $index => $column
                ) {
                    $query->where(
                        $foreignKey['foreign_columns'][$index],
                        $databaseValues[$column],
                    );
                }

                if (! $query->exists()) {
                    throw TenantImportException::invalidArchive(
                        "deferred reference [{$node->table}."
                        . implode(', ', $columns)
                        . '] does not resolve inside the imported tenant',
                    );
                }
            }
        }
    }

    /**
     * Return destination rows keyed by collision-free portable identity.
     *
     * @param list<array{
     *     archive: array<string, mixed>,
     *     canonical: array<string, mixed>,
     *     destination_owned: list<string>,
     *     transformer: null|TenantTableTransformer
     * }> $rows
     * @return array<string, array<string, mixed>>
     */
    protected function existingRows(
        TenantTableNode $node,
        string $tenantKey,
        array $rows,
    ): array {
        if ($rows === []) {
            return [];
        }

        $portableKey = $node->effectivePortableKey();
        $keyMetadata = array_intersect_key(
            $node->columns,
            array_flip($portableKey),
        );
        $databaseKeys = [];

        foreach ($rows as $row) {
            $databaseKeys[] = $this->codec->importColumnBindings(
                $node->driver,
                $keyMetadata,
                array_intersect_key(
                    $row['canonical'],
                    $keyMetadata,
                ),
                "{$node->table} portable key",
            );
        }

        $query = $this->connection()
            ->table($node->table)
            ->select(array_keys($node->columns));
        $this->constrainTenant(
            $query,
            $node->table,
            $tenantKey,
        );
        $this->whereIdentities($query, $portableKey, $databaseKeys);
        $existing = [];

        foreach ($query->get() as $databaseRow) {
            $canonical = $this->codec->export(
                $node,
                (array) $databaseRow,
            );
            $existing[$this->codec->portableKeyIdentity(
                $node,
                $canonical,
            )] = $canonical;
        }

        return $existing;
    }

    /**
     * Ensure an existing destination row exactly matches its archive row.
     *
     * @param array{
     *     archive: array<string, mixed>,
     *     canonical: array<string, mixed>,
     *     destination_owned: list<string>,
     *     transformer: null|TenantTableTransformer
     * } $expected
     * @param array<string, mixed> $actual
     */
    protected function ensureRowMatches(
        TenantTableNode $node,
        array $expected,
        array $actual,
    ): void {
        $projection = array_diff_key(
            $expected['canonical'],
            array_flip($expected['destination_owned']),
        );
        $columns = array_intersect_key(
            $node->columns,
            $projection,
        );
        $actualProjection = array_intersect_key($actual, $projection);

        if (! $this->codec->matchesColumns(
            $node->driver,
            $columns,
            $projection,
            $actualProjection,
            "{$node->table} archive-owned projection",
        )) {
            throw TenantImportException::invalidArchive(
                "destination row in [{$node->table}] conflicts with the archive-owned projection",
            );
        }

        $expected['transformer']?->ensureDestinationStateIsValid(
            $expected['archive'],
            $actual,
        );
    }

    /**
     * Transform one archive row for destination import, or return null when the destination does not keep it.
     *
     * @param array<string, mixed> $archiveRow
     * @return null|array{
     *     archive: array<string, mixed>,
     *     canonical: array<string, mixed>,
     *     destination_owned: list<string>,
     *     transformer: null|TenantTableTransformer
     * }
     */
    protected function transformForImport(
        TenantTableNode $node,
        array $archiveRow,
    ): ?array {
        $transformer = $this->transformer($node);
        $canonical = $transformer === null ? $archiveRow : $transformer->import($archiveRow);

        if ($canonical === null) {
            return null;
        }

        if (array_is_list($canonical)) {
            $class = $node->transformer ?? 'none';

            throw MisconfigurationException::because(
                "table transformer [{$class}] for [{$node->table}] returned a list during import. Return one associative destination row.",
            );
        }

        foreach ($node->effectivePortableKey() as $column) {
            if (
                ! array_key_exists($column, $archiveRow)
                || ! array_key_exists($column, $canonical)
                || $canonical[$column] !== $archiveRow[$column]
            ) {
                $class = $node->transformer ?? 'none';
                $columns = implode(', ', $node->effectivePortableKey());

                throw MisconfigurationException::because(
                    "table transformer [{$class}] for [{$node->table}] must preserve portable key [{$columns}] exactly during import.",
                );
            }
        }

        $destinationOwned = $transformer?->destinationOwnedFields(
            $archiveRow,
        ) ?? [];

        if (
            ! array_is_list($destinationOwned)
            || count(array_unique($destinationOwned))
                !== count($destinationOwned)
            || ! array_all(
                $destinationOwned,
                static fn (mixed $field): bool => is_string($field)
                    && $field !== '',
            )
        ) {
            throw MisconfigurationException::because(
                "table transformer [{$node->transformer}] for [{$node->table}] returned invalid destination-owned fields.",
            );
        }

        foreach ($destinationOwned as $field) {
            if (! isset($node->columns[$field])) {
                throw MisconfigurationException::because(
                    "table transformer [{$node->transformer}] for [{$node->table}] owns unknown destination field [{$field}].",
                );
            }
        }

        foreach ($canonical as $field => $_value) {
            if (! is_string($field) || ! isset($node->columns[$field])) {
                throw TenantImportException::invalidArchive(
                    "transformed row for [{$node->table}] contains unknown column [{$field}]",
                );
            }
        }

        foreach ($node->columns as $field => $_column) {
            if (
                ! in_array($field, $destinationOwned, true)
                && ! array_key_exists($field, $canonical)
            ) {
                throw TenantImportException::invalidArchive(
                    "transformed row for [{$node->table}] is missing archive-owned column [{$field}]",
                );
            }
        }

        return [
            'archive' => $archiveRow,
            'canonical' => $canonical,
            'destination_owned' => $destinationOwned,
            'transformer' => $transformer,
        ];
    }

    /**
     * Return database values for every transformed field.
     *
     * @param array<string, mixed> $canonical
     * @return array<string, mixed>
     */
    protected function databaseValues(
        TenantTableNode $node,
        array $canonical,
    ): array {
        $columns = array_intersect_key($node->columns, $canonical);

        return $this->codec->importColumnBindings(
            $node->driver,
            $columns,
            $canonical,
            $node->table,
        );
    }

    /**
     * Read and verify one directly addressed archive object.
     */
    protected function readObject(
        Filesystem $disk,
        TenantArchivePath $path,
        TenantArchiveManifest $manifest,
        string $group,
        string $groupIdentity,
        int $sequence,
        int $objectCount,
        int $totalRows,
        Closure $callback,
        ?TenantArchiveObjectHeader $previous = null,
    ): TenantArchiveObjectHeader {
        if ($sequence < 1 || $sequence > $objectCount) {
            throw TenantImportException::invalidArchive(
                "archive group [{$group}] has an invalid object cursor",
            );
        }

        $object = TenantArchiveObject::create($group, $sequence);
        $objectPath = $path->finalObject($object->path);

        if ($sequence > 1 && $previous === null) {
            $previousObject = TenantArchiveObject::create(
                $group,
                $sequence - 1,
            );
            $previous = $this->reader->readHeader(
                $disk,
                $path->finalObject($previousObject->path),
                $previousObject,
                $manifest->operationUuid,
                $groupIdentity,
            );
        }

        return $this->reader->read(
            disk: $disk,
            path: $objectPath,
            object: $object,
            operationUuid: $manifest->operationUuid,
            groupIdentity: $groupIdentity,
            callback: function (
                TenantArchiveObjectHeader $header,
                mixed $stream,
            ) use (
                $callback,
                $sequence,
                $objectCount,
                $totalRows,
                $objectPath,
                $group,
            ): TenantArchiveObjectHeader {
                if (
                    $sequence === $objectCount
                    && $header->cumulativeRowCount !== $totalRows
                ) {
                    throw TenantImportException::invalidArchive(
                        "archive group [{$group}] does not contain its declared row total",
                    );
                }

                $callback($header, $stream, $objectPath);

                return $header;
            },
            previous: $previous,
        );
    }

    /**
     * Decode every row from one verified bounded object.
     *
     * @param resource $stream
     * @return list<array<string, mixed>>
     */
    protected function rows(mixed $stream, string $path): array
    {
        return iterator_to_array(
            $this->reader->rows($stream, $path),
            preserve_keys: false,
        );
    }

    /**
     * Return the ordered read-only preflight groups.
     *
     * @param list<TenantTableNode> $nodes
     * @return list<array<string, mixed>>
     */
    protected function preflightGroups(
        TenantArchiveManifest $manifest,
        array $nodes,
    ): array {
        $root = $this->rootNode($nodes, $manifest);
        $rootEntry = $manifest->tableOrFail($root->table);
        $groups = [[
            'kind' => 'root',
            'group' => TenantArchiveGroup::table($root->table),
            'identity' => $manifest->tableGroupIdentityOrFail(
                $root->table,
            ),
            'object_count' => $rootEntry['object_count'],
            'row_count' => $rootEntry['row_count'],
            'node' => $root,
        ]];
        $domain = $this->nodeByTable($this->domainTable(), $nodes);
        $domainEntry = $manifest->tableOrFail($domain->table);
        $groups[] = [
            'kind' => 'domains',
            'group' => TenantArchiveGroup::table($domain->table),
            'identity' => $manifest->tableGroupIdentityOrFail(
                $domain->table,
            ),
            'object_count' => $domainEntry['object_count'],
            'row_count' => $domainEntry['row_count'],
            'node' => $domain,
        ];

        foreach ($nodes as $node) {
            if ($node->exportExcluded) {
                continue;
            }

            foreach ($node->globalReferences as $reference) {
                $entry = $manifest->globalReferenceOrFail(
                    $reference,
                );
                $groups[] = [
                    'kind' => 'reference',
                    'group' => TenantArchiveGroup::globalReference(
                        $reference->table,
                        $reference->columns,
                        $reference->foreignTable,
                        $reference->foreignColumns,
                    ),
                    'identity' => $manifest->globalReferenceGroupIdentityOrFail(
                        $reference,
                    ),
                    'object_count' => $entry['object_count'],
                    'row_count' => $entry['fact_count'],
                    'node' => $node,
                    'reference' => $reference,
                ];
            }

            foreach ($node->globalMorphs as $morph) {
                $entry = $manifest->globalMorphOrFail($morph);
                $groups[] = [
                    'kind' => 'morph',
                    'group' => TenantArchiveGroup::globalMorph(
                        $morph->table,
                        $morph->morph,
                        $morph->alias,
                    ),
                    'identity' => $manifest->globalMorphGroupIdentityOrFail(
                        $morph,
                    ),
                    'object_count' => $entry['object_count'],
                    'row_count' => $entry['fact_count'],
                    'node' => $node,
                    'morph' => $morph,
                ];
            }
        }

        return $groups;
    }

    /**
     * Ensure the destination graph matches the archive contract.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function ensureSchemaMatches(
        TenantArchiveManifest $manifest,
        array $nodes,
    ): void {
        $tables = 0;
        $references = 0;
        $morphs = 0;

        foreach ($nodes as $node) {
            if ($node->exportExcluded) {
                continue;
            }

            ++$tables;
            $manifest->ensureTablePortableKeyMatches(
                $node->table,
                $node->effectivePortableKey(),
            );
            $manifest->ensureTableProjectionMatches(
                $node->table,
                $node->archiveName,
                $node->transformerVersion,
            );

            foreach ($node->globalReferences as $reference) {
                ++$references;
                $descriptors = $this->codec->globalReferenceDescriptors($node, $reference);
                $manifest->ensureGlobalReferenceMatches($reference, $descriptors['identity'], $descriptors['compatibility']);
            }

            foreach ($node->globalMorphs as $morph) {
                ++$morphs;
                $descriptors = $this->codec->globalMorphDescriptors($node, $morph);
                $manifest->ensureGlobalMorphMatches($morph, $descriptors['identity'], $descriptors['compatibility']);
            }
        }

        if (
            count($manifest->tables) !== $tables
            || count($manifest->globalReferences) !== $references
            || count($manifest->globalMorphs) !== $morphs
        ) {
            throw TenantImportException::invalidArchive(
                'the destination table or dependency declarations do not match manifest.json',
            );
        }

        if (
            $manifest->rootTable !== $this->rootTable()
            || $manifest->schemaFingerprint
                !== $this->fingerprint->fingerprint($nodes)
        ) {
            throw TenantImportException::invalidArchive(
                'the destination portable schema does not match manifest.json',
            );
        }

        $root = $this->rootNode($nodes, $manifest);
        $entry = $manifest->tableOrFail($root->table);

        if ($entry['object_count'] !== 1 || $entry['row_count'] !== 1) {
            throw TenantImportException::invalidArchive(
                'the tenant root group must contain exactly one object and one row',
            );
        }
    }

    /**
     * Read one committed archive manifest.
     */
    protected function readManifest(
        string $diskName,
        TenantArchivePath $path,
    ): TenantArchiveManifest {
        $disk = $this->preflight->exportDisk($diskName);
        $json = $disk->get($path->manifest());

        if (! is_string($json)) {
            throw TenantImportException::invalidArchive(
                "manifest.json could not be read from [{$path->prefix}] on disk [{$diskName}]",
            );
        }

        return TenantArchiveManifest::fromJson($json);
    }

    /**
     * Ensure an archive row belongs to the manifest tenant.
     *
     * @param array<string, mixed> $row
     */
    protected function ensureRowIsOwned(
        TenantTableNode $node,
        array $row,
        string $tenantKey,
    ): void {
        $column = $node->table === $this->rootTable()
            ? $this->tenantModel()->getKeyName()
            : 'tenant_id';

        if (($row[$column] ?? null) !== $tenantKey) {
            throw TenantImportException::invalidArchive(
                "table [{$node->table}] contains a row owned by another tenant",
            );
        }
    }

    /**
     * Ensure the archive root carries its canonical destination slug.
     *
     * @param array<string, mixed> $row
     */
    protected function ensureRootSlugIsValid(
        array $row,
        string $tenantKey,
    ): void {
        $slug = $row['slug'] ?? null;
        $tenant = $this->tenantModel();

        if (! is_string($slug) || $slug === '') {
            throw TenantImportException::invalidSlug(
                is_string($slug) ? $slug : '',
                'it is empty or malformed',
            );
        }

        if ($tenant->normalizeSlug($slug) !== $slug) {
            throw TenantImportException::invalidSlug(
                $slug,
                'it is not in the destination model\'s canonical form',
            );
        }

        if (
            $tenantKey !== Tenant::LANDLORD_KEY
            && $tenant->isReservedSlug($slug)
        ) {
            throw TenantImportException::invalidSlug(
                $slug,
                'it is reserved in this environment',
            );
        }
    }

    /**
     * Add a bounded single- or composite-identity predicate.
     *
     * @param list<string> $columns
     * @param list<array<string, mixed>> $identities
     */
    protected function whereIdentities(
        Builder $query,
        array $columns,
        array $identities,
    ): void {
        if (count($columns) === 1) {
            $column = $columns[0];
            $query->whereIn(
                $column,
                array_column($identities, $column),
            );

            return;
        }

        $query->where(function (Builder $query) use (
            $columns,
            $identities,
        ): void {
            foreach ($identities as $identity) {
                $query->orWhere(function (Builder $query) use (
                    $columns,
                    $identity,
                ): void {
                    foreach ($columns as $column) {
                        $query->where($column, $identity[$column]);
                    }
                });
            }
        });
    }

    /**
     * Constrain one query to an exact portable key.
     *
     * @param array<string, mixed> $canonicalRow
     */
    protected function wherePortableKey(
        Builder $query,
        TenantTableNode $node,
        array $canonicalRow,
    ): void {
        $metadata = array_intersect_key(
            $node->columns,
            array_flip($node->effectivePortableKey()),
        );
        $values = $this->codec->importColumnBindings(
            $node->driver,
            $metadata,
            array_intersect_key($canonicalRow, $metadata),
            "{$node->table} portable key",
        );

        foreach ($values as $column => $value) {
            $query->where($column, $value);
        }
    }

    /**
     * Constrain one owned-table query to the target tenant.
     */
    protected function constrainTenant(
        Builder $query,
        string $table,
        string $tenantKey,
    ): void {
        if ($table === $this->rootTable()) {
            $query->where(
                $this->tenantModel()->getKeyName(),
                $tenantKey,
            );

            return;
        }

        $query->where('tenant_id', $tenantKey);
    }

    /**
     * Determine whether a unique violation identifies the slug index.
     */
    protected function isSlugConflict(
        UniqueConstraintViolationException $exception,
    ): bool {
        return $exception->columns === ['slug']
            || (
                $exception->index !== null
                && $exception->index === $this->defaultSlugIndex()
            );
    }

    /**
     * Return Blueprint's default unique-index name for the root slug.
     */
    protected function defaultSlugIndex(): string
    {
        $connection = $this->connection();

        if ($connection->getSchemaGrammar() === null) {
            // Direct Blueprint construction bypasses the builder that
            // normally initializes this lazy connection grammar.
            $connection->useDefaultSchemaGrammar();
        }

        $blueprint = new Blueprint($connection, $this->rootTable());
        $command = $blueprint->unique('slug');
        $index = $command->get('index');

        if (! is_string($index)) {
            throw new LogicException(
                'Blueprint did not produce a slug unique-index name.',
            );
        }

        return $index;
    }

    /**
     * Return the configured per-delivery object budget.
     */
    protected function objectBudget(): int
    {
        return $this->config->integer(
            'tenancy.data_operations.chunks_per_delivery',
        );
    }

    /**
     * Return every exported graph node in deterministic order.
     *
     * @param list<TenantTableNode> $nodes
     * @return list<TenantTableNode>
     */
    protected function exportedNodes(array $nodes): array
    {
        return array_values(array_filter(
            $nodes,
            static fn (TenantTableNode $node): bool => ! $node->exportExcluded,
        ));
    }

    /**
     * Return the root graph node.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function rootNode(
        array $nodes,
        TenantArchiveManifest $manifest,
    ): TenantTableNode {
        return $this->nodeByTable($manifest->rootTable, $nodes);
    }

    /**
     * Return one graph node by table.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function nodeByTable(
        string $table,
        array $nodes,
    ): TenantTableNode {
        foreach ($nodes as $node) {
            if ($node->table === $table) {
                return $node;
            }
        }

        throw TenantImportException::invalidArchive(
            "destination graph has no tenant-owned table [{$table}]",
        );
    }

    /**
     * Resolve one table transformer.
     */
    protected function transformer(
        TenantTableNode $node,
    ): ?TenantTableTransformer {
        if ($node->transformer === null) {
            return null;
        }

        return $this->container->make($node->transformer);
    }

    /**
     * Find the target tenant, optionally locking it for update.
     */
    protected function findTenant(
        string $tenantKey,
        bool $lock = false,
    ): ?Tenant {
        $query = $this->tenantModel()
            ->newQuery()
            ->useWritePdo()
            ->whereKey($tenantKey);

        if ($lock) {
            $query->lockForUpdate();
        }

        /** @var null|Tenant */
        return $query->first();
    }

    /**
     * Return the tenant database connection.
     */
    protected function connection(): Connection
    {
        return $this->tenantModel()->getConnection();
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
     * Return the configured tenant root table.
     */
    protected function rootTable(): string
    {
        return $this->tenantModel()->getTable();
    }

    /**
     * Return the configured tenant-domain table.
     */
    protected function domainTable(): string
    {
        return (new TenantDomain)->getTable();
    }
}
