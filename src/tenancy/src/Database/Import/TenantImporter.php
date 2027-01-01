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
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\MySqlConnection;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\JoinClause;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Database\UniqueConstraintViolationException;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Cache\TenantAccessCache;
use Hypervel\Tenancy\Contracts\ArchivesTenantFiles;
use Hypervel\Tenancy\Contracts\TenantArchiveParticipant;
use Hypervel\Tenancy\Contracts\TenantTableTransformer;
use Hypervel\Tenancy\Database\Archive\TenantArchiveDeliveryBudget;
use Hypervel\Tenancy\Database\Archive\TenantArchiveFile;
use Hypervel\Tenancy\Database\Archive\TenantArchiveFileTransfer;
use Hypervel\Tenancy\Database\Archive\TenantArchiveGroup;
use Hypervel\Tenancy\Database\Archive\TenantArchiveIdentity;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObject;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectHeader;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectReader;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\Archive\TenantArchiveRecord;
use Hypervel\Tenancy\Database\Archive\TenantArchiveResult;
use Hypervel\Tenancy\Database\Archive\TenantArchiveRowCodec;
use Hypervel\Tenancy\Database\Archive\TenantArchiveSchemaFingerprint;
use Hypervel\Tenancy\Database\Archive\TenantArchiveSQLiteNumbers;
use Hypervel\Tenancy\Database\Archive\TenantArchiveStatementLimits;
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
use Hypervel\Tenancy\Filesystem\TenantFilesystemDriver;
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
use function array_diff;
use function array_diff_key;
use function array_fill;
use function array_fill_keys;
use function array_filter;
use function array_flip;
use function array_intersect;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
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
use function strlen;

/**
 * @phpstan-type PreparedRow array{identity: string, archive: array<string, mixed>, canonical: array<string, mixed>, destination_owned: list<string>, transformer: null|TenantTableTransformer, files?: list<TenantArchiveFile>}
 */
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
        protected TenantArchiveFileTransfer $files,
        protected TenantFilesystemDriver $filesystems,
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
            $this->participantsForImport($manifest);
            $this->ensureRowsFit($manifest, $nodes, new TenantArchiveStatementLimits, checkReplay: true);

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
     * Determine whether this archive has already activated its tenant.
     */
    public function completedImport(
        string $tenantKey,
        string $manifestHash,
    ): bool {
        return $this->hasActivated($this->findTenant($tenantKey), $manifestHash);
    }

    /**
     * Recognize a committed activation even after suspension or archival.
     */
    private function hasActivated(?Tenant $tenant, string $manifestHash): bool
    {
        return $tenant !== null
            && $tenant->getTenantStatus() !== TenantStatus::Provisioning
            && $tenant->activated_at !== null
            && $tenant->imported_manifest_hash === $manifestHash;
    }

    /**
     * Determine whether the restore still owns the destination.
     *
     * @phpstan-assert-if-true =Tenant $tenant
     */
    private function ownsShell(?Tenant $tenant, string $manifestHash): bool
    {
        return $tenant !== null
            && $tenant->getTenantStatus() === TenantStatus::Provisioning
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

        // A delayed job may still refresh its lease after activation or after
        // setup has changed restored data. Its cursor alone cannot authorize a write.
        $tenant = $this->findTenant($tenantKey, full: $cursor->stage === TenantImportStage::Datasets
            || ($cursor->stage === TenantImportStage::Insert && $manifest->hasFiles()));
        if ($this->hasActivated($tenant, $manifestHash)) {
            return new ImportDeliveryResult(true, $cursor);
        }

        $pending = $this->ownsShell($tenant, $manifestHash);
        if ($pending && isset($tenant->import_finalization['skipped_rows'])) {
            $cursor = new TenantImportCursor(
                stage: TenantImportStage::Finalize,
                skippedRows: $tenant->import_finalization['skipped_rows'],
            );
        }

        if (! $pending && in_array($cursor->stage, [TenantImportStage::Insert, TenantImportStage::Restore, TenantImportStage::Datasets, TenantImportStage::Finalize], true)) {
            throw TenantImportException::staleShellChanged($tenantKey);
        }

        // Discard resolves the old shell's owners independently of the incoming archive.
        $participants = $cursor->stage === TenantImportStage::Discard
            ? []
            : $this->participantsForImport($manifest, $pending ? ($tenant->import_finalization['participants'] ?? []) : null);

        return match ($cursor->stage) {
            TenantImportStage::Preflight => $this->preflightDelivery(
                $disk,
                $path,
                $manifest,
                $nodes,
                $cursor,
                $tenant,
                $pending,
            ),
            TenantImportStage::Prepare => $this->prepareDelivery(
                $disk,
                $path,
                $manifest,
                $manifestHash,
                $nodes,
                $tenant,
                $operationUuid,
                $participants,
            ),
            TenantImportStage::Discard => $this->discardDelivery(
                $tenantKey,
                $operationUuid,
                $cursor->expectedStaleManifestHash,
                $cursor->discardInitial,
                $pending,
            ),
            TenantImportStage::Insert => $this->insertDelivery(
                $disk,
                $path,
                $manifest,
                $nodes,
                $cursor,
                $tenant,
            ),
            TenantImportStage::Restore => $this->restoreDelivery(
                $disk,
                $path,
                $manifest,
                $nodes,
                $cursor,
            ),
            TenantImportStage::Datasets => $this->datasetDelivery($disk, $path, $manifest, $participants, $cursor, $tenant),
            TenantImportStage::Finalize => $this->finalizeDelivery(
                $manifest,
                $manifestHash,
                $cursor,
            ),
        };
    }

    /**
     * Require a destination for every source declaration, including empty groups.
     *
     * @param null|list<string> $recorded
     * @return array<array-key, TenantArchiveParticipant>
     */
    private function participantsForImport(TenantArchiveManifest $manifest, ?array $recorded = null): array
    {
        $participants = $this->preflight->archiveParticipants();
        if ($recorded !== null) {
            $registered = array_map(strval(...), array_keys($participants));
            if ($recorded !== $registered) {
                throw TenantImportException::participantsChanged($recorded, $registered);
            }
        }

        foreach ($manifest->participants as $entry) {
            if (! isset($participants[$entry['key']])) {
                throw TenantImportException::incompatibleDestination("dataset [{$entry['key']}] is not registered");
            }
        }

        return $participants;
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
        ?Tenant $tenant,
        bool $pending,
    ): ImportDeliveryResult {
        $groups = $this->preflightGroups($manifest, $nodes);
        $limits = new TenantArchiveStatementLimits;
        if (! $pending && $cursor->index === 0 && $cursor->nextObject === 1) {
            $this->ensureRowsFit($manifest, $nodes, $limits, checkReplay: false);
        }
        $budget = new TenantArchiveDeliveryBudget($this->config);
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
                largestRowBytes: $group['largest_row_bytes'],
                callback: function (
                    TenantArchiveObjectHeader $_header,
                    mixed $stream,
                    string $objectPath,
                ) use (
                    $group,
                    $manifest,
                    $limits,
                    $tenant,
                    &$seenPlatformDomainKeys,
                    &$projectedPrimaryRoleSlots,
                ): void {
                    $rows = $this->rows($stream, $objectPath);
                    match ($group['kind']) {
                        'root' => $this->preflightRoot(
                            $rows,
                            $group['node'],
                            $manifest,
                            $tenant,
                        ),
                        'domains' => $this->preflightDomains(
                            $rows,
                            $group['node'],
                            $manifest,
                            $seenPlatformDomainKeys,
                            $projectedPrimaryRoleSlots,
                        ),
                        'reference', 'morph' => $this->connection()->withPinnedSession(
                            fn () => $this->ensureDependencyRowsMatch($group['node'], $group['dependency'], $rows, $limits),
                            reconnect: false,
                        ),
                        default => throw new LogicException(
                            'Unknown tenant import preflight group.',
                        ),
                    };
                },
                previous: $previous,
            );

            $budget->consume($previous->rowBytes);
            if ($nextObject === $group['object_count']) {
                ++$index;
                $nextObject = 1;
                $previous = null;
            } else {
                ++$nextObject;
            }

            if ($budget->exhausted()) {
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
     * @param array<array-key, TenantArchiveParticipant> $participants
     */
    protected function prepareDelivery(
        Filesystem $disk,
        TenantArchivePath $path,
        TenantArchiveManifest $manifest,
        string $manifestHash,
        array $nodes,
        ?Tenant $current,
        string $operationUuid,
        array $participants,
    ): ImportDeliveryResult {
        $absent = $current === null;
        $this->ensureTargetIsAvailable($current);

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
            largestRowBytes: $entry['largest_row_bytes'],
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

        $this->ensureRowIsOwned($node, $archiveRow, $manifest->tenantKey, $this->tenantModel()->getKeyName());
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
        $databaseRow['import_finalization'] = null;

        // Check the proposed destination before fencing an earlier import for deletion.
        $destination = $this->tenantModel()->setRawAttributes($databaseRow, false);
        if ($participants !== []) {
            $this->tenancy->forTenant($destination, static function () use ($participants, $destination, $manifest, $absent): void {
                foreach ($manifest->participants as $entry) {
                    ConnectionResolver::releaseIdleConnections();
                    $participants[$entry['key']]->validateImport($destination, $manifest);
                }
                if ($absent) {
                    foreach ($participants as $participant) {
                        ConnectionResolver::releaseIdleConnections();
                        $participant->ensureDestinationIsEmpty($destination);
                    }
                }
            });
        }

        // The worker that fences the old shell must have checked the incoming archive.
        if ($current !== null && ! $this->ownsShell($current, $manifestHash)) {
            return $this->discardDelivery($manifest->tenantKey, $operationUuid, $current->imported_manifest_hash);
        }

        $shell = null;
        if ($absent) {
            $shell = $destination;
            $claims = [];
            if ($manifest->hasFiles() || $manifest->hasDatasetChunks()) {
                $claims['roots'] = $this->filesystems->claimImportRoots($shell);
            }
            if ($participants !== []) {
                $claims['participants'] = array_map(strval(...), array_keys($participants));
            }
            if ($claims !== []) {
                $shell->import_finalization = $claims;
            }
        }

        try {
            $next = $this->connection()->transaction(function () use (
                $manifest,
                $manifestHash,
                $shell,
                $node,
                $archiveRow,
            ): TenantImportCursor {
                $tenant = $this->findTenant(
                    $manifest->tenantKey,
                    lock: true,
                );

                if ($tenant !== null) {
                    if ($this->ownsShell($tenant, $manifestHash)) {
                        return new TenantImportCursor(
                            stage: TenantImportStage::Insert,
                        );
                    }

                    throw TenantImportException::targetExists(
                        $manifest->tenantKey,
                    );
                }

                if ($shell === null) {
                    throw TenantImportException::staleShellChanged($manifest->tenantKey);
                }
                $shell->withLifecycleMutation(static fn () => ModelPersistence::save($shell));

                // Roll back before cleanup can use a destination changed by a creation listener.
                $this->insertObject($node, $manifest->tenantKey, [$archiveRow], new TenantArchiveStatementLimits);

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
        ?string $expectedStaleManifestHash,
        bool $initial = true,
        bool $pending = false,
    ): ImportDeliveryResult {
        if ($expectedStaleManifestHash === null) {
            throw TenantImportException::invalidArchive(
                'the stale-shell discard cursor has no manifest hash',
            );
        }

        if ($pending) {
            return new ImportDeliveryResult(false, new TenantImportCursor(stage: TenantImportStage::Prepare));
        }

        $result = $this->purger->discardImportShell(
            tenantKey: $tenantKey,
            operationUuid: $operationUuid,
            expectedStaleManifestHash: $expectedStaleManifestHash,
            initial: $initial,
        );

        if ($result->completed) {
            return new ImportDeliveryResult(false, new TenantImportCursor(
                stage: TenantImportStage::Prepare,
            ));
        }

        return new ImportDeliveryResult(false, new TenantImportCursor(
            stage: TenantImportStage::Discard,
            expectedStaleManifestHash: $expectedStaleManifestHash,
            discardInitial: ! $result->initialStageCompleted,
        ), blockedBy: $result->blockedBy, waiting: ! $result->initialStageCompleted);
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
        Tenant $tenant,
    ): ImportDeliveryResult {
        $nodes = $this->exportedNodes($nodes);
        $limits = new TenantArchiveStatementLimits;
        $budget = new TenantArchiveDeliveryBudget($this->config);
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
                largestRowBytes: $entry['largest_row_bytes'],
                callback: function (
                    TenantArchiveObjectHeader $header,
                    mixed $stream,
                    string $objectPath,
                ) use ($node, $manifest, $limits, &$skippedRows, $tenant, $disk, $path): void {
                    $rows = $node->archivesFiles
                        ? iterator_to_array($this->reader->records($stream, $objectPath, $header), false)
                        : $this->rows($stream, $objectPath);

                    if ($header->fileCount > 0) {
                        [$keys, $accessKeys, $skipped] = $this->insertObject(
                            $node,
                            $manifest->tenantKey,
                            $rows,
                            $limits,
                            fn (array $missing) => $this->insertWithFiles($node, $missing, $limits, $tenant, $disk, $path, $manifest->operationUuid),
                        );
                    } else {
                        [$keys, $accessKeys, $skipped] = $this->connection()->transaction(
                            fn (): array => $this->insertObject($node, $manifest->tenantKey, $rows, $limits),
                        );
                    }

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
                fileCount: $entry['file_count'],
                fileBytes: $entry['file_bytes'],
            );

            $budget->consume($previous->rowBytes + $previous->fileBytes);
            if ($nextObject === $entry['object_count']) {
                ++$index;
                $nextObject = 1;
                $previous = null;
            } else {
                ++$nextObject;
            }

            if ($budget->exhausted()) {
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
        $budget = new TenantArchiveDeliveryBudget($this->config);
        $index = $cursor->index;
        $nextObject = $cursor->nextObject;
        $previous = null;

        while (isset($nodes[$index])) {
            $node = $nodes[$index];
            $entry = $manifest->tableOrFail($node->table);

            if ($node->deferredReferences === [] || $entry['object_count'] === 0) {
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
                largestRowBytes: $entry['largest_row_bytes'],
                callback: function (
                    TenantArchiveObjectHeader $header,
                    mixed $stream,
                    string $objectPath,
                ) use ($node, $manifest): void {
                    if ($node->archivesFiles) {
                        $rows = [];
                        foreach ($this->reader->records($stream, $objectPath, $header) as $record) {
                            $rows[] = $record->row;
                        }
                    } else {
                        $rows = $this->rows($stream, $objectPath);
                    }
                    $this->connection()->transaction(fn () => $this->restoreObject($node, $manifest->tenantKey, $rows));
                },
                previous: $previous,
                fileCount: $entry['file_count'],
                fileBytes: $entry['file_bytes'],
            );

            $budget->consume($previous->rowBytes);
            if ($nextObject === $entry['object_count']) {
                ++$index;
                $nextObject = 1;
                $previous = null;
            } else {
                ++$nextObject;
            }

            if ($budget->exhausted()) {
                return new ImportDeliveryResult(false, new TenantImportCursor(
                    stage: TenantImportStage::Restore,
                    index: $index,
                    nextObject: $nextObject,
                    skippedRows: $cursor->skippedRows,
                ));
            }
        }

        return new ImportDeliveryResult(false, new TenantImportCursor(
            stage: $manifest->hasDatasetChunks() ? TenantImportStage::Datasets : TenantImportStage::Finalize,
            skippedRows: $cursor->skippedRows,
        ));
    }

    /**
     * Restore independent chunks after the last cyclic reference is in place.
     *
     * @param array<array-key, TenantArchiveParticipant> $participants
     */
    private function datasetDelivery(
        Filesystem $disk,
        TenantArchivePath $path,
        TenantArchiveManifest $manifest,
        array $participants,
        TenantImportCursor $cursor,
        Tenant $tenant,
    ): ImportDeliveryResult {
        // @phpstan-ignore offsetAccess.notFound (the import has written its roots to the finalization record by this point)
        $this->filesystems->ensureImportRootsMatch($tenant->import_finalization['roots']);
        $budget = new TenantArchiveDeliveryBudget($this->config);
        $index = $cursor->index;
        $sequence = $cursor->nextObject;
        while (isset($manifest->participants[$index])) {
            $entry = $manifest->participants[$index];
            if ($entry['object_count'] === 0) {
                ++$index;

                continue;
            }

            $key = $entry['key'];
            $group = TenantArchiveGroup::participant($key);
            $identity = TenantArchiveIdentity::group($manifest->archiveIdentity, $group, $key, (string) $entry['version']);
            $participant = $participants[$key];
            $previous = null;
            $restore = function (TenantArchiveObjectHeader $header, mixed $stream, string $objectPath) use (
                $entry,
                $disk,
                $path,
                $manifest,
                $tenant,
                $participant,
                &$result,
            ): void {
                $record = $this->reader->datasetRecord($stream, $objectPath, $header);
                $largest = $record->row['largest_file_bytes'];
                if ($largest > $entry['largest_file_bytes']
                    || ($header->sequence === $entry['object_count'] && $largest !== $entry['largest_file_bytes'])) {
                    throw TenantImportException::invalidArchive("dataset [{$entry['key']}] does not match its largest file size");
                }

                $source = TenantArchivePath::dataset($manifest->operationUuid, $entry['key'], $header->sequence);
                $result = $this->files->read(
                    $record->files[0],
                    $disk,
                    $path->finalObject($source),
                    fn (mixed $contents): TenantArchiveResult => $this->tenancy->forTenant(
                        $tenant,
                        static fn (): TenantArchiveResult => $participant->import($tenant, $manifest, $record->row['metadata'], $contents),
                    ),
                );
            };

            do {
                $previous = $this->readObject(
                    disk: $disk,
                    path: $path,
                    manifest: $manifest,
                    group: $group,
                    groupIdentity: $identity,
                    sequence: $sequence,
                    objectCount: $entry['object_count'],
                    totalRows: $entry['object_count'],
                    largestRowBytes: null,
                    callback: $restore,
                    previous: $previous,
                    fileCount: $entry['object_count'],
                    fileBytes: $entry['file_bytes'],
                );
                $budget->consume($previous->rowBytes + $previous->fileBytes);
                $last = $sequence === $entry['object_count'];
                /** @var TenantArchiveResult $result The reader ran the restore callback. */
                if ($result->completed && $last) {
                    ++$index;
                    $sequence = 1;
                } elseif ($result->completed) {
                    ++$sequence;
                }

                if (! $result->completed || $budget->exhausted()) {
                    return new ImportDeliveryResult(false, new TenantImportCursor(
                        stage: TenantImportStage::Datasets,
                        index: $index,
                        nextObject: $sequence,
                        skippedRows: $cursor->skippedRows,
                    ), blockedBy: $result->blocked ? "participant:{$key}" : null, waiting: ! $result->completed);
                }
            } while (! $last);
        }

        return new ImportDeliveryResult(false, new TenantImportCursor(
            stage: TenantImportStage::Finalize,
            skippedRows: $cursor->skippedRows,
        ));
    }

    /**
     * Complete required setup before making the restored tenant available.
     */
    protected function finalizeDelivery(
        TenantArchiveManifest $manifest,
        string $manifestHash,
        TenantImportCursor $cursor,
    ): ImportDeliveryResult {
        foreach ($this->preflight->cacheInvalidators() as $invalidator) {
            $invalidator->invalidateTenantCache($manifest->tenantKey);
        }

        $finalizers = $this->preflight->importFinalizers();
        $connection = $this->connection();
        $tenantKey = $manifest->tenantKey;
        if ($finalizers !== []) {
            $tenant = $connection->transaction(function () use ($tenantKey, $manifestHash, $cursor): ?Tenant {
                $tenant = $this->lockPendingShell($tenantKey, $manifestHash);
                // Once setup starts, replaying the archive could overwrite destination settings.
                if ($tenant !== null && ! isset($tenant->import_finalization['skipped_rows'])) {
                    $tenant->import_finalization = [...($tenant->import_finalization ?? []), 'skipped_rows' => $cursor->skippedRows];
                    $this->saveImportState($tenant);
                }

                return $tenant;
            });

            if ($tenant === null) {
                return new ImportDeliveryResult(true, $cursor);
            }

            // @phpstan-ignore offsetAccess.notFound (the import has written its skipped rows to the finalization record by this point)
            $skippedRows = $tenant->import_finalization['skipped_rows'];
            $this->tenancy->withImportFinalization($tenant, $manifestHash, static function () use ($finalizers, $manifest, $skippedRows): void {
                foreach ($finalizers as $finalizer) {
                    ConnectionResolver::releaseIdleConnections();
                    $finalizer->finalize($manifest, $skippedRows);
                }
            });
        } else {
            $skippedRows = $cursor->skippedRows;
        }

        // Setup can commit changes to the root. Activate a freshly locked copy.
        $activated = $connection->transaction(function () use ($tenantKey, $manifestHash): bool {
            $tenant = $this->lockPendingShell($tenantKey, $manifestHash);
            if ($tenant === null) {
                return false;
            }

            $tenant->import_finalization = null;
            $tenant->status = TenantStatus::Active;
            $tenant->activated_at = CarbonImmutable::now()->ceilSecond();
            $tenant->archived_at = null;
            $tenant->purge_eligible_at = null;
            $this->saveImportState($tenant);

            return true;
        });

        if ($activated && $this->events->hasListeners(TenantImported::class)) {
            try {
                $this->events->dispatch(new TenantImported($manifest, $skippedRows));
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
     * Lock the shell for a lifecycle transition, returning null if already activated.
     */
    private function lockPendingShell(string $tenantKey, string $manifestHash): ?Tenant
    {
        $tenant = $this->findTenant($tenantKey, lock: true);
        if ($this->hasActivated($tenant, $manifestHash)) {
            return null;
        }

        if (! $this->ownsShell($tenant, $manifestHash)) {
            throw TenantImportException::staleShellChanged($tenantKey);
        }

        return $tenant;
    }

    /**
     * Keep the timestamps restored from the archive or written by a finalizer.
     */
    private function saveImportState(Tenant $tenant): void
    {
        $tenant->withLifecycleMutation(static fn () => $tenant::withoutTimestamps(
            static fn () => ModelPersistence::save($tenant),
        ));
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
        ?Tenant $tenant,
    ): void {
        if (count($rows) !== 1) {
            throw TenantImportException::invalidArchive(
                'the tenant root object must contain exactly one row',
            );
        }

        $row = $rows[0];
        $this->ensureRowIsOwned($node, $row, $manifest->tenantKey, $this->tenantModel()->getKeyName());
        $this->ensureRootSlugIsValid($row, $manifest->tenantKey);
        $this->transformForImport($node, $row);
        $this->ensureTargetIsAvailable($tenant);
    }

    /**
     * Only an unfinished import may be resumed or replaced.
     */
    private function ensureTargetIsAvailable(?Tenant $tenant): void
    {
        if (
            $tenant !== null
            && ! $tenant->isDiscardingImportShell()
            && (
                $tenant->getTenantStatus() !== TenantStatus::Provisioning
                || $tenant->imported_manifest_hash === null
            )
        ) {
            throw TenantImportException::targetExists($tenant->getTenantKey());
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
     * Verify one global dependency ledger against the pinned destination session.
     *
     * @param list<array<string, mixed>> $rows
     */
    protected function ensureDependencyRowsMatch(
        TenantTableNode $node,
        TenantGlobalReference|TenantGlobalMorph $dependency,
        array $rows,
        TenantArchiveStatementLimits $limits,
    ): void {
        $label = $dependency->label();
        $compatibilityColumns = $dependency->targetCompatibilityColumns;
        if ($dependency instanceof TenantGlobalReference) {
            $table = $dependency->foreignTable;
            $identityColumns = $dependency->targetIdentityColumns;
        } else {
            $table = $dependency->targetTable;
            $identityColumns = [$dependency->targetKey => $dependency->targetKeyMetadata];
        }
        $identityNames = array_keys($identityColumns);
        sort($identityNames);
        $compatibilityNames = array_keys($compatibilityColumns);
        sort($compatibilityNames);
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
        }

        $columns = array_values(array_unique([...$identityNames, ...$compatibilityNames]));
        $compatibilityRows = [];
        if ($node->driver === 'sqlite' && $compatibilityColumns !== []) {
            $compatibilityRows = TenantArchiveSQLiteNumbers::project(
                $this->connection(),
                $this->codec,
                $compatibilityColumns,
                array_column($rows, 'compatibility'),
                "{$label} compatibility",
            );
        }

        foreach ($this->lookupBatches($limits, $table, $identityNames, $columns, $databaseIdentities) as [$indexes, $query]) {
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

            foreach ($indexes as $index) {
                $fact = $rows[$index];
                $key = $this->codec->columnsIdentity(
                    $node->driver,
                    $identityColumns,
                    $fact['identity'],
                    "{$label} identity",
                );
                $databaseRow = $found[$key] ?? null;
                if ($databaseRow === null) {
                    throw TenantDataOperationException::missingGlobalDependencyTarget(
                        $label,
                        json_encode($fact['identity'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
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
                    $encodedIdentity = json_encode($fact['identity'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                    throw TenantImportException::invalidArchive(
                        "destination dependency [{$label}] target [{$encodedIdentity}] has incompatible values",
                    );
                }
            }
        }
    }

    /**
     * Insert missing rows and verify rows already committed by a prior delivery.
     *
     * @param list<array<string, mixed>|TenantArchiveRecord> $archiveRows
     * @param null|Closure(list<PreparedRow>): void $insertWithFiles
     * @return array{list<string>, list<string>, int} repository cache keys, access-cache keys, and skipped row count
     */
    protected function insertObject(
        TenantTableNode $node,
        string $tenantKey,
        array $archiveRows,
        TenantArchiveStatementLimits $limits,
        ?Closure $insertWithFiles = null,
    ): array {
        $cacheKeys = [];
        $accessKeys = [];
        $isDomainTable = $node->table === $this->domainTable();
        $accessInvalidator = $this->accessCache->tableInvalidator($node->table);
        $owner = $this->ownerColumn($node->table);
        $prepared = [];
        $skipped = 0;

        foreach ($archiveRows as $record) {
            $archiveRow = $record instanceof TenantArchiveRecord ? $record->row : $record;
            $this->ensureRowIsOwned($node, $archiveRow, $tenantKey, $owner);
            $transformed = $this->transformForImport(
                $node,
                $archiveRow,
            );

            if ($transformed === null) {
                ++$skipped;

                continue;
            }

            if ($isDomainTable) {
                $cacheKeys[] = $this->repository->domainCacheKey(
                    (string) $transformed['canonical']['domain'],
                );
                $cacheKeys[] = $this->repository->primaryHostnameCacheKey(
                    $tenantKey,
                    (string) $transformed['canonical']['type'],
                );
            }

            // Bulk inserts bypass observers, so evict cached access decisions for restored and replayed rows.
            if ($accessInvalidator !== null) {
                $accessKey = ($accessInvalidator['cacheKey'])($tenantKey, $transformed['canonical']);

                if ($accessKey !== null) {
                    $accessKeys[] = $accessKey;
                }
            }

            $transformed['identity'] = $this->codec->portableKeyIdentity($node, $transformed['canonical']);
            if ($record instanceof TenantArchiveRecord) {
                $transformed['files'] = $record->files;
            }
            $prepared[] = $transformed;
        }

        if ($prepared !== []) {
            $missing = $this->missingRows($node, $tenantKey, $prepared, $limits);
            if ($insertWithFiles !== null) {
                // Finish all replay checks before staging even the first attachment.
                $insertWithFiles(iterator_to_array($missing, false));
            } else {
                $this->insertMissing($node, $missing, $limits);
            }
        }

        return [$cacheKeys, $accessKeys, $skipped];
    }

    /**
     * Stage every missing file in tenant scope before opening the writer transaction.
     *
     * @param list<PreparedRow> $missing
     */
    private function insertWithFiles(
        TenantTableNode $node,
        array $missing,
        TenantArchiveStatementLimits $limits,
        Tenant $tenant,
        Filesystem $disk,
        TenantArchivePath $path,
        string $exportUuid,
    ): void {
        if ($missing === []) {
            return;
        }

        $group = TenantArchiveGroup::table($node->table);
        $columns = array_flip($node->effectivePortableKey());
        $operations = [];
        foreach ($missing as $row) {
            $transformer = $row['transformer'];
            if (! $transformer instanceof ArchivesTenantFiles) {
                throw MisconfigurationException::because("the transformer for [{$node->table}] must implement " . ArchivesTenantFiles::class . '.');
            }

            $key = array_intersect_key($row['archive'], $columns);
            // @phpstan-ignore offsetAccess.notFound (only rows from objects that hold files reach this method)
            foreach ($row['files'] as $file) {
                $source = $path->file($exportUuid, $group, $key, $file->name);
                $operations[] = fn () => $this->files->read(
                    $file,
                    $disk,
                    $source,
                    static fn (mixed $stream) => $transformer->restoreFile($row['canonical'], $file, $stream),
                );
            }
        }

        // @phpstan-ignore offsetAccess.notFound (the import has written its roots to the finalization record by this point)
        $this->filesystems->ensureImportRootsMatch($tenant->import_finalization['roots']);
        $this->tenancy->forTenant($tenant, function () use ($operations, $node, $missing, $limits): void {
            $targets = $this->files->transfer($operations);
            $this->connection()->transaction(fn () => $this->insertMissing($node, $missing, $limits, $targets));
        });
    }

    /**
     * Batch the final destination values, including any reconstructed inline bytes.
     *
     * @param iterable<PreparedRow> $missing
     * @param list<mixed> $targets
     */
    private function insertMissing(TenantTableNode $node, iterable $missing, TenantArchiveStatementLimits $limits, array $targets = []): void
    {
        $query = $this->connection()->table($node->table);
        $columns = array_fill_keys(array_keys($node->columns), null);
        $sql = $query->getGrammar()->compileInsert($query, [$columns]);
        $batches = $limits->batches(
            $query->getConnection(),
            $this->insertBindings($node, $missing, $targets, $query->getConnection()),
            $this->config->integer('tenancy.data_operations.chunk_bytes'),
            strlen($sql),
            3 * count($columns) + 2,
            [],
            $node->table,
            'insert',
        );
        foreach ($batches as $batch) {
            $query->insert($batch);
        }
    }

    /**
     * Attach staged files in declaration order, then validate and convert the complete row.
     *
     * @param iterable<PreparedRow> $missing
     * @param list<mixed> $targets
     * @return iterable<int, array<string, mixed>>
     */
    private function insertBindings(TenantTableNode $node, iterable $missing, array $targets, ConnectionInterface $connection): iterable
    {
        $offset = 0;
        $deferred = $node->deferredColumns();
        foreach ($missing as $row) {
            $canonical = $row['canonical'];
            $transformer = $row['transformer'];
            if ($transformer instanceof ArchivesTenantFiles && ! empty($row['files'])) {
                foreach ($row['files'] as $file) {
                    $canonical = $transformer->attachFile($canonical, $file, $targets[$offset++], $connection);
                }

                $owned = array_flip(array_diff($row['destination_owned'], $node->effectivePortableKey(), $deferred, ['tenant_id']));
                foreach ($node->columns as $column => $_column) {
                    if (! isset($owned[$column]) && (! array_key_exists($column, $canonical) || $canonical[$column] !== $row['canonical'][$column])) {
                        throw MisconfigurationException::because("the file transformer for [{$node->table}] changed protected column [{$column}].");
                    }
                }
            }

            // Both file callbacks need the original projection, even when an
            // insert must wait for Restore to fill a cyclic reference.
            foreach ($deferred as $column) {
                $canonical[$column] = null;
            }
            $transformer?->ensureDestinationStateIsValid($row['archive'], $canonical);
            yield $this->codec->importColumnBindings($node->driver, $node->columns, $canonical, $node->table);
        }
    }

    /**
     * Verify replayed rows in lookup batches and yield only missing rows.
     *
     * @param list<PreparedRow> $prepared
     * @return iterable<int, PreparedRow>
     */
    protected function missingRows(
        TenantTableNode $node,
        string $tenantKey,
        array $prepared,
        TenantArchiveStatementLimits $limits,
    ): iterable {
        $isRootTable = $node->table === $this->rootTable();
        $deferred = $node->deferredColumns();

        foreach ($this->existingRows($node, $tenantKey, $prepared, $limits) as [$indexes, $existing]) {
            $comparisons = [];
            if ($node->driver === 'sqlite' && $existing !== []) {
                foreach ($indexes as $index) {
                    $row = $prepared[$index];
                    if (isset($existing[$row['identity']])) {
                        $comparisons[$index] = array_diff_key($row['canonical'], array_flip($row['destination_owned']));
                    }
                }
                $comparisons = TenantArchiveSQLiteNumbers::project($this->connection(), $this->codec, $node->columns, $comparisons, $node->table);
            }

            foreach ($indexes as $index) {
                $row = $prepared[$index];
                $actual = $existing[$row['identity']] ?? null;

                if ($actual !== null) {
                    $row['canonical'] = $comparisons[$index] ?? $row['canonical'];
                    // Restore writes all deferred columns together. A replay may see the
                    // initial nulls or the exact values already restored from this archive.
                    if ($deferred !== [] && array_all($deferred, static fn (string $column): bool => $actual[$column] === null)) {
                        foreach ($deferred as $column) {
                            $row['canonical'][$column] = null;
                        }
                    }
                    $this->ensureRowMatches($node, $row, $actual);

                    continue;
                }

                if ($isRootTable) {
                    throw TenantImportException::staleShellChanged(
                        $tenantKey,
                    );
                }

                yield $row;
            }
        }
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
        $connection = $this->connection();
        $owner = $this->ownerColumn($node->table);
        $deferred = array_intersect_key($node->columns, array_flip($node->deferredColumns()));
        $keyColumns = array_intersect_key($node->columns, array_flip($node->effectivePortableKey()));
        $keys = [];
        $verify = null;

        foreach ($archiveRows as $archiveRow) {
            $this->ensureRowIsOwned($node, $archiveRow, $tenantKey, $owner);
            $transformed = $this->transformForImport($node, $archiveRow);
            if ($transformed === null) {
                continue;
            }

            $row = $transformed['canonical'];
            $values = array_intersect_key($row, $deferred);
            if (array_all($values, static fn (mixed $value): bool => $value === null)) {
                continue;
            }

            $key = $this->codec->importColumnBindings(
                $node->driver,
                $keyColumns,
                array_intersect_key($row, $keyColumns),
                "{$node->table} portable key",
            );
            $databaseValues = $this->codec->importColumnBindings(
                $node->driver,
                $deferred,
                $values,
                "{$node->table} deferred references",
            );

            // A later reference can depend on a key restored earlier in this object.
            $query = $connection->table($node->table)->where($owner, $tenantKey);
            foreach ($key as $column => $value) {
                $query->where($column, $value);
            }
            $query->update($databaseValues);

            if ($connection instanceof SQLiteConnection) {
                $verify ??= ! $connection->getSchemaBuilder()->pragma('foreign_keys');
                if ($verify) {
                    $keys[] = $key;
                }
            }
        }

        if ($keys !== []) {
            $this->verifyRestoredReferences($node, $tenantKey, array_keys($deferred), $keys);
        }
    }

    /**
     * Check stored tuples before commit when SQLite isn't enforcing foreign keys.
     *
     * @param list<string> $deferred
     * @param list<array<string, mixed>> $keys
     */
    protected function verifyRestoredReferences(
        TenantTableNode $node,
        string $tenantKey,
        array $deferred,
        array $keys,
    ): void {
        $globals = array_column($node->globalReferences, 'foreignTable');
        $limits = new TenantArchiveStatementLimits;
        $columns = $node->effectivePortableKey();

        foreach ($node->foreignKeys as $reference) {
            // A wider foreign key can share just one column with a deferred reference.
            if (in_array($reference['foreign_table'], $globals, true) || array_intersect($deferred, $reference['columns']) === []) {
                continue;
            }

            $parent = $this->connection()->table($reference['foreign_table'], 'parent')->selectRaw('1');
            $children = [];
            foreach ($reference['columns'] as $index => $column) {
                $child = "target.{$column}";
                $children[] = $child;

                // As in export, let the parent's affinity and collation govern equality.
                $parent->whereColumn(
                    "parent.{$reference['foreign_columns'][$index]}",
                    '=',
                    $parent->raw('+' . $parent->getGrammar()->wrap($child)),
                );
            }

            foreach ($this->lookupBatches($limits, $node->table, $columns, $columns, $keys, $tenantKey) as [, $query]) {
                if ($query->whereNotNull($children)->whereNotExists($parent)->exists()) {
                    throw TenantImportException::invalidArchive(
                        "deferred reference [{$node->table}."
                        . implode(', ', $reference['columns'])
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
     * @return iterable<array{list<int>, array<string, array<string, mixed>>}>
     */
    protected function existingRows(
        TenantTableNode $node,
        string $tenantKey,
        array $rows,
        TenantArchiveStatementLimits $limits,
    ): iterable {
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

        $batches = $this->lookupBatches($limits, $node->table, $portableKey, array_keys($node->columns), $databaseKeys, $tenantKey);
        foreach ($batches as [$indexes, $query]) {
            $existing = [];
            foreach ($query->get() as $databaseRow) {
                $canonical = $this->codec->export($node, (array) $databaseRow);
                $existing[$this->codec->portableKeyIdentity($node, $canonical)] = $canonical;
            }

            yield [$indexes, $existing];
        }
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

        if ($transformer !== null) {
            $this->codec->ensureIdentityIsPreserved($node, $archiveRow, $canonical, 'import');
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
            if (array_key_exists($field, $canonical)) {
                continue;
            }

            if (! in_array($field, $destinationOwned, true)) {
                throw TenantImportException::invalidArchive(
                    "transformed row for [{$node->table}] is missing archive-owned column [{$field}]",
                );
            }

            // Restore rebuilds cyclic references from import() alone, after file attachment.
            if (array_any($node->deferredReferences, static fn (array $columns): bool => in_array($field, $columns, true))) {
                throw MisconfigurationException::because(
                    "table transformer [{$node->transformer}] for [{$node->table}] must return deferred column [{$field}] during import, even when null.",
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
        ?int $largestRowBytes,
        Closure $callback,
        ?TenantArchiveObjectHeader $previous = null,
        int $fileCount = 0,
        int $fileBytes = 0,
    ): TenantArchiveObjectHeader {
        if ($sequence < 1 || $sequence > $objectCount) {
            throw TenantImportException::invalidArchive(
                "archive group [{$group}] has an invalid object cursor",
            );
        }

        ConnectionResolver::releaseIdleConnections();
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
                $largestRowBytes,
                $fileCount,
                $fileBytes,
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

                if ($largestRowBytes !== null && ($header->largestRowBytes > $largestRowBytes
                    || ($sequence === $objectCount && $header->largestRowBytes !== $largestRowBytes))) {
                    throw TenantImportException::invalidArchive(
                        "archive group [{$group}] does not match its declared largest row size",
                    );
                }

                if ($header->cumulativeFileCount > $fileCount || $header->cumulativeFileBytes > $fileBytes
                    || ($sequence === $objectCount && ($header->cumulativeFileCount !== $fileCount || $header->cumulativeFileBytes !== $fileBytes))) {
                    throw TenantImportException::invalidArchive("archive group [{$group}] does not match its declared file totals");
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
            'largest_row_bytes' => $rootEntry['largest_row_bytes'],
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
            'largest_row_bytes' => $domainEntry['largest_row_bytes'],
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
                    'largest_row_bytes' => $entry['largest_row_bytes'],
                    'node' => $node,
                    'dependency' => $reference,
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
                    'largest_row_bytes' => $entry['largest_row_bytes'],
                    'node' => $node,
                    'dependency' => $morph,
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
                $node->archivesFiles,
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
        ConnectionResolver::releaseIdleConnections();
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
        string $column = 'tenant_id',
    ): void {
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
     * Build destination queries for bounded batches of converted keys.
     *
     * @param list<string> $columns
     * @param list<string> $selection
     * @param list<array<string, mixed>> $identities
     * @return iterable<array{list<int>, Builder}>
     */
    protected function lookupBatches(
        TenantArchiveStatementLimits $limits,
        string $table,
        array $columns,
        array $selection,
        array $identities,
        ?string $tenantKey = null,
    ): iterable {
        if ($identities === []) {
            return;
        }

        $query = $this->connection()->table($table, 'target')->requireWriter()
            ->select(array_map(static fn (string $column): string => "target.{$column}", $selection));
        if ($tenantKey !== null) {
            $query->where('target.' . $this->ownerColumn($table), $tenantKey);
        }

        $single = clone $query;
        $this->whereIdentities($single, $columns, [$identities[0]]);
        $width = count($columns);
        $batches = $limits->batches(
            $query->getConnection(),
            $identities,
            $this->config->integer('tenancy.data_operations.chunk_bytes'),
            strlen($single->toSql()),
            $width === 1 ? 3 : 3 * $width + 2,
            $query->getBindings(),
            $table,
            'lookup',
        );

        foreach ($batches as $batch) {
            $lookup = clone $query;
            $this->whereIdentities($lookup, $columns, $batch);

            yield [array_keys($batch), $lookup];
        }
    }

    /**
     * Add a bounded single- or composite-identity predicate.
     *
     * @param list<string> $columns
     * @param array<int, array<string, mixed>> $identities
     */
    protected function whereIdentities(
        Builder $query,
        array $columns,
        array $identities,
    ): void {
        if (count($columns) === 1) {
            $column = $columns[0];
            $query->whereIn(
                "target.{$column}",
                array_column($identities, $column),
            );

            return;
        }

        $tuple = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $tuples = implode(', ', array_fill(0, count($identities), $tuple));
        $bindings = [];
        foreach ($identities as $identity) {
            foreach ($columns as $column) {
                $bindings[] = $identity[$column];
            }
        }

        // SQLite can scan the entire table for tuple IN and hits its expression
        // depth limit for OR chains. Join from the bound keys using the target's collation.
        if ($query->getConnection()->getDriverName() === 'sqlite') {
            $query->joinSub("values {$tuples}", 'ids', static function (JoinClause $join) use ($columns): void {
                foreach ($columns as $index => $column) {
                    $join->on("target.{$column}", '=', 'ids.column' . ($index + 1));
                }
            })->addBinding($bindings, 'join');

            return;
        }

        $names = $query->getGrammar()->columnize($columns);
        $query->whereRaw("({$names}) in ({$tuples})", $bindings);
    }

    /**
     * Resolve the ownership column once for a batch of rows.
     */
    protected function ownerColumn(string $table): string
    {
        $tenant = $this->tenantModel();

        return $table === $tenant->getTable() ? $tenant->getKeyName() : 'tenant_id';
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
     * Reject unchanged rows known to exceed the writer limit before creating a shell.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function ensureRowsFit(
        TenantArchiveManifest $manifest,
        array $nodes,
        TenantArchiveStatementLimits $limits,
        bool $checkReplay,
    ): void {
        $connection = $this->connection();
        if (! $connection instanceof MySqlConnection) {
            return;
        }

        $limit = $limits->packetLimit($connection);
        foreach ($nodes as $node) {
            if ($node->exportExcluded || $node->transformer !== null || $node->deferredReferences !== []) {
                continue;
            }

            $largest = $manifest->tableOrFail($node->table)['largest_row_bytes'];
            if ($largest >= $limit) {
                // Replay may only need the keys of rows already present.
                if ($checkReplay && $this->ownsShell($this->findTenant($manifest->tenantKey), $manifest->hash())) {
                    return;
                }

                throw TenantImportException::packetTooLarge($node->table, 'insert', $largest, $limit);
            }
        }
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
     * Load the full writer row only for locked mutations and tenant storage.
     */
    protected function findTenant(
        string $tenantKey,
        bool $lock = false,
        bool $full = false,
    ): ?Tenant {
        $tenant = $this->tenantModel();
        $query = $tenant->newQuery()
            ->requireWriter()
            ->whereKey($tenantKey);

        if ($lock) {
            $query->lockForUpdate();
        } elseif (! $full) {
            $query->select([$tenant->getKeyName(), 'status', 'activated_at', 'imported_manifest_hash', 'import_finalization', 'purge_started_at']);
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
        /** @var class-string<Tenant> $class */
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
