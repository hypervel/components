<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Export;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Query\Builder;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Tenancy\Contracts\ConstrainsTenantExport;
use Hypervel\Tenancy\Contracts\TenantTableTransformer;
use Hypervel\Tenancy\Database\Archive\TenantArchiveGroup;
use Hypervel\Tenancy\Database\Archive\TenantArchiveIdentity;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObject;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectHeader;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectReader;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectWriter;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\Archive\TenantArchiveRowCodec;
use Hypervel\Tenancy\Database\Archive\TenantArchiveSchemaFingerprint;
use Hypervel\Tenancy\Database\Archive\TenantArchiveTailFinder;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Database\Graph\TenantGlobalMorph;
use Hypervel\Tenancy\Database\Graph\TenantGlobalReference;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantExporting;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Exceptions\TenantNotFoundException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use RuntimeException;

use function array_flip;
use function array_is_list;
use function array_key_exists;
use function array_key_first;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function is_array;
use function json_encode;
use function str_contains;
use function strrpos;
use function substr;

class TenantExporter
{
    /**
     * Create the tenant exporter.
     */
    public function __construct(
        protected Repository $config,
        protected Container $container,
        protected DatabaseManager $database,
        protected DataOperationPreflight $preflight,
        protected TenantArchiveSchemaFingerprint $fingerprint,
        protected TenantArchiveRowCodec $codec,
        protected TenantArchiveObjectReader $reader,
        protected TenantArchiveObjectWriter $writer,
        protected TenantArchiveTailFinder $tails,
        protected TenantArchivePublisher $publisher,
        protected TenancyManager $tenancy,
        protected Dispatcher $events,
    ) {
    }

    /**
     * Validate an export while its tenant and archive-path leases are held.
     */
    public function preflightExport(
        string $tenantKey,
        string $diskName,
        TenantArchivePath $path,
    ): ?string {
        return $this->tenancy->withoutTenantScope(function () use (
            $tenantKey,
            $diskName,
            $path,
        ): ?string {
            $this->preflight->validateForExport();
            $disk = $this->preflight->exportDisk($diskName);
            $this->sourceTenant($tenantKey);
            $this->publisher->ensurePathIsAvailable(
                $disk,
                $diskName,
                $path,
            );

            return $this->preflight->exportCommitId();
        });
    }

    /**
     * Run one bounded export delivery using the same start time across retries and continuations.
     */
    public function export(
        string $tenantKey,
        string $operationUuid,
        string $diskName,
        TenantArchivePath $path,
        CarbonImmutable $asOf,
        ?TenantArchiveManifest $candidate = null,
        bool $initial = false,
        ?string $commitId = null,
    ): ExportDeliveryResult {
        try {
            return $this->tenancy->withoutTenantScope(
                fn (): ExportDeliveryResult => $this->run(
                    tenantKey: $tenantKey,
                    asOf: $asOf,
                    operationUuid: $operationUuid,
                    diskName: $diskName,
                    path: $path,
                    candidate: $candidate,
                    initial: $initial,
                    commitId: $commitId,
                ),
            );
        } catch (TenantImportException $exception) {
            throw TenantDataOperationException::invalidExportArchiveState(
                $operationUuid,
                $diskName,
                $path->prefix,
                $exception->getMessage(),
                $exception,
            );
        }
    }

    /**
     * Execute one export delivery without tenant scoping.
     */
    protected function run(
        string $tenantKey,
        CarbonImmutable $asOf,
        string $operationUuid,
        string $diskName,
        TenantArchivePath $path,
        ?TenantArchiveManifest $candidate,
        bool $initial,
        ?string $commitId,
    ): ExportDeliveryResult {
        $disk = $this->preflight->exportDisk($diskName);
        $committed = $this->publisher->readCommittedManifest(
            $disk,
            $diskName,
            $path,
        );

        if ($committed !== null) {
            if (
                $committed->tenantKey !== $tenantKey
                || $committed->operationUuid !== $operationUuid
            ) {
                throw TenantDataOperationException::archivePathOccupied(
                    $diskName,
                    $path->prefix,
                    $committed->operationUuid,
                );
            }

            return new ExportDeliveryResult(true, $committed);
        }

        if (
            $candidate !== null
            && (
                $candidate->tenantKey !== $tenantKey
                || $candidate->operationUuid !== $operationUuid
            )
        ) {
            throw TenantDataOperationException::invalidExportArchiveState(
                $operationUuid,
                $diskName,
                $path->prefix,
                'the carried candidate belongs to another tenant or export operation',
            );
        }

        $nodes = $this->preflight->validateForExport();
        $this->sourceTenant($tenantKey);

        if ($candidate !== null) {
            $this->ensureCandidateIsCurrent(
                $candidate,
                $nodes,
                $diskName,
                $path,
            );

            return $this->publisher->publish(
                $disk,
                $diskName,
                $path,
                $candidate,
            );
        }

        if ($initial && $this->events->hasListeners(TenantExporting::class)) {
            $this->events->dispatch(new TenantExporting(
                $tenantKey,
                $operationUuid,
            ));
        }

        $remainingObjects = $this->config->integer(
            'tenancy.data_operations.chunks_per_delivery',
        );
        $writer = $this->connection();
        $replica = $commitId === null ? null : $this->database->connection($writer->getName() . '::read');
        $source = new TenantExportSource($asOf, $writer, $replica, $commitId);
        $archive = $this->archiveFacts($tenantKey, $nodes);

        if (! $this->produceTables(
            $disk,
            $path,
            $operationUuid,
            $archive['identity'],
            $tenantKey,
            $source,
            $nodes,
            $remainingObjects,
        )) {
            return new ExportDeliveryResult(false);
        }

        $this->validateMorphRows($tenantKey, $source, $nodes);

        if (! $this->produceReferences(
            $disk,
            $path,
            $operationUuid,
            $archive['identity'],
            $tenantKey,
            $source,
            $nodes,
            $remainingObjects,
        )) {
            return new ExportDeliveryResult(false);
        }

        if (! $this->produceMorphs(
            $disk,
            $path,
            $operationUuid,
            $archive['identity'],
            $tenantKey,
            $source,
            $nodes,
            $remainingObjects,
        )) {
            return new ExportDeliveryResult(false);
        }

        return new ExportDeliveryResult(
            false,
            $this->createCandidate(
                disk: $disk,
                tenantKey: $tenantKey,
                asOf: $asOf,
                operationUuid: $operationUuid,
                nodes: $nodes,
                schemaFingerprint: $archive['schema_fingerprint'],
                sourceDriver: $archive['source_driver'],
                archiveIdentity: $archive['identity'],
                path: $path,
            ),
        );
    }

    /**
     * Produce every exported table group.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function produceTables(
        Filesystem $disk,
        TenantArchivePath $path,
        string $operationUuid,
        string $archiveIdentity,
        string $tenantKey,
        TenantExportSource $source,
        array $nodes,
        int &$remainingObjects,
    ): bool {
        foreach ($nodes as $node) {
            if ($node->exportExcluded) {
                continue;
            }

            $group = TenantArchiveGroup::table($node->table);
            $groupIdentity = TenantArchiveIdentity::group(
                $archiveIdentity,
                $group,
                $node->archiveName,
                $node->transformerVersion,
            );

            if (! $this->produceTable(
                $disk,
                $path,
                $operationUuid,
                $groupIdentity,
                $tenantKey,
                $source,
                $node,
                $remainingObjects,
            )) {
                return false;
            }
        }

        return true;
    }

    /**
     * Produce one tenant-table group.
     */
    protected function produceTable(
        Filesystem $disk,
        TenantArchivePath $path,
        string $operationUuid,
        string $groupIdentity,
        string $tenantKey,
        TenantExportSource $source,
        TenantTableNode $node,
        int &$remainingObjects,
    ): bool {
        $group = TenantArchiveGroup::table($node->table);
        $prefix = $path->temporaryPrefix($operationUuid);
        $tail = $this->tails->find($disk, $prefix, $group);
        $previous = null;
        $cursor = null;

        if ($tail > 0) {
            try {
                $facts = $this->readTail(
                    $disk,
                    $prefix,
                    $group,
                    $tail,
                    $operationUuid,
                    $groupIdentity,
                );
                $previous = $facts['header'];
                $cursor = $this->portableKey(
                    $node,
                    $facts['row'],
                    'archive tail',
                );
            } catch (TenantImportException) {
                [$previous, $cursor] = $this->tablePredecessor(
                    $disk,
                    $prefix,
                    $group,
                    $tail,
                    $operationUuid,
                    $groupIdentity,
                    $node,
                );
                $rows = $this->tableRows($node, $tenantKey, $source, $cursor);

                if ($rows === []) {
                    $this->deleteTemporaryTail(
                        $disk,
                        $prefix,
                        $group,
                        $tail,
                    );

                    return true;
                }

                $previous = $this->writeTableObject(
                    $disk,
                    $path,
                    $operationUuid,
                    $groupIdentity,
                    $node,
                    $tail,
                    $rows,
                    $previous,
                );
                $cursor = $this->portableKey(
                    $node,
                    $rows[array_key_last($rows)],
                    'exported row',
                );

                if (--$remainingObjects === 0) {
                    return false;
                }
            }
        }

        while (true) {
            $rows = $this->tableRows($node, $tenantKey, $source, $cursor);

            if ($rows === []) {
                return true;
            }

            $sequence = ($previous->sequence ?? 0) + 1;
            $previous = $this->writeTableObject(
                $disk,
                $path,
                $operationUuid,
                $groupIdentity,
                $node,
                $sequence,
                $rows,
                $previous,
            );
            $cursor = $this->portableKey(
                $node,
                $rows[array_key_last($rows)],
                'exported row',
            );

            if (--$remainingObjects === 0) {
                return false;
            }
        }
    }

    /**
     * Produce every global-reference dependency group.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function produceReferences(
        Filesystem $disk,
        TenantArchivePath $path,
        string $operationUuid,
        string $archiveIdentity,
        string $tenantKey,
        TenantExportSource $source,
        array $nodes,
        int &$remainingObjects,
    ): bool {
        foreach ($nodes as $node) {
            if ($node->exportExcluded) {
                continue;
            }

            foreach ($node->globalReferences as $reference) {
                $group = TenantArchiveGroup::globalReference(
                    $reference->table,
                    $reference->columns,
                    $reference->foreignTable,
                    $reference->foreignColumns,
                );
                $identity = TenantArchiveIdentity::group(
                    $archiveIdentity,
                    $group,
                    null,
                    null,
                );

                if (! $this->produceReference(
                    $disk,
                    $path,
                    $operationUuid,
                    $identity,
                    $tenantKey,
                    $source,
                    $node,
                    $reference,
                    $remainingObjects,
                )) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Produce one global-reference dependency group.
     */
    protected function produceReference(
        Filesystem $disk,
        TenantArchivePath $path,
        string $operationUuid,
        string $groupIdentity,
        string $tenantKey,
        TenantExportSource $source,
        TenantTableNode $node,
        TenantGlobalReference $reference,
        int &$remainingObjects,
    ): bool {
        $this->ensureReferenceTargetsExist(
            $node,
            $reference,
            $tenantKey,
            $source,
        );
        $group = TenantArchiveGroup::globalReference(
            $reference->table,
            $reference->columns,
            $reference->foreignTable,
            $reference->foreignColumns,
        );

        return $this->produceLedger(
            disk: $disk,
            path: $path,
            operationUuid: $operationUuid,
            groupIdentity: $groupIdentity,
            group: $group,
            rows: fn (?array $cursor): array => $this->referenceRows(
                $node,
                $reference,
                $tenantKey,
                $source,
                $cursor,
            ),
            remainingObjects: $remainingObjects,
        );
    }

    /**
     * Produce every global-morph dependency group.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function produceMorphs(
        Filesystem $disk,
        TenantArchivePath $path,
        string $operationUuid,
        string $archiveIdentity,
        string $tenantKey,
        TenantExportSource $source,
        array $nodes,
        int &$remainingObjects,
    ): bool {
        foreach ($nodes as $node) {
            if ($node->exportExcluded) {
                continue;
            }

            foreach ($node->globalMorphs as $morph) {
                $this->ensureMorphTargetsExist(
                    $node,
                    $morph,
                    $tenantKey,
                    $source,
                );
                $group = TenantArchiveGroup::globalMorph(
                    $morph->table,
                    $morph->morph,
                    $morph->alias,
                );
                $identity = TenantArchiveIdentity::group(
                    $archiveIdentity,
                    $group,
                    null,
                    null,
                );

                if (! $this->produceLedger(
                    disk: $disk,
                    path: $path,
                    operationUuid: $operationUuid,
                    groupIdentity: $identity,
                    group: $group,
                    rows: fn (?array $cursor): array => $this->morphRows(
                        $node,
                        $morph,
                        $tenantKey,
                        $source,
                        $cursor,
                    ),
                    remainingObjects: $remainingObjects,
                )) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Produce one dependency-ledger group.
     *
     * @param callable(null|array<string, mixed>): list<array<string, mixed>> $rows
     */
    protected function produceLedger(
        Filesystem $disk,
        TenantArchivePath $path,
        string $operationUuid,
        string $groupIdentity,
        string $group,
        callable $rows,
        int &$remainingObjects,
    ): bool {
        $prefix = $path->temporaryPrefix($operationUuid);
        $tail = $this->tails->find($disk, $prefix, $group);
        $previous = null;
        $cursor = null;

        if ($tail > 0) {
            try {
                $facts = $this->readTail(
                    $disk,
                    $prefix,
                    $group,
                    $tail,
                    $operationUuid,
                    $groupIdentity,
                );
                $previous = $facts['header'];
                $cursor = $this->ledgerIdentity($facts['row'], $group);
            } catch (TenantImportException) {
                [$previous, $cursor] = $this->ledgerPredecessor(
                    $disk,
                    $prefix,
                    $group,
                    $tail,
                    $operationUuid,
                    $groupIdentity,
                );
                $chunk = $rows($cursor);

                if ($chunk === []) {
                    $this->deleteTemporaryTail(
                        $disk,
                        $prefix,
                        $group,
                        $tail,
                    );

                    return true;
                }

                $previous = $this->writeObject(
                    $disk,
                    $path,
                    $operationUuid,
                    $groupIdentity,
                    $group,
                    $tail,
                    $chunk,
                    $previous,
                );
                $cursor = $this->ledgerIdentity(
                    $chunk[array_key_last($chunk)],
                    $group,
                );

                if (--$remainingObjects === 0) {
                    return false;
                }
            }
        }

        while (true) {
            $chunk = $rows($cursor);

            if ($chunk === []) {
                return true;
            }

            $sequence = ($previous->sequence ?? 0) + 1;
            $previous = $this->writeObject(
                $disk,
                $path,
                $operationUuid,
                $groupIdentity,
                $group,
                $sequence,
                $chunk,
                $previous,
            );
            $cursor = $this->ledgerIdentity(
                $chunk[array_key_last($chunk)],
                $group,
            );

            if (--$remainingObjects === 0) {
                return false;
            }
        }
    }

    /**
     * Return one bounded transformed table chunk.
     *
     * @param null|array<string, mixed> $cursor
     * @return list<array<string, mixed>>
     */
    protected function tableRows(
        TenantTableNode $node,
        string $tenantKey,
        TenantExportSource $source,
        ?array $cursor,
    ): array {
        $portableKey = $node->effectivePortableKey();
        $records = $source->read(function (Connection $connection) use ($node, $tenantKey, $source, $cursor, $portableKey): Collection {
            $query = $this->exportQuery($connection, $node, $tenantKey, $source, array_keys($node->columns));

            $this->afterCursor($query, $portableKey, $cursor);

            foreach ($portableKey as $column) {
                $query->orderBy($column);
            }

            return $query->limit($this->chunkSize())->get();
        });
        $rows = [];

        foreach ($records as $row) {
            $rows[] = $this->transformForExport($node, (array) $row);
        }

        return $rows;
    }

    /**
     * Select the exportable tenant rows before joining any global dependency.
     *
     * @param list<string> $columns
     */
    protected function exportQuery(
        Connection $connection,
        TenantTableNode $node,
        string $tenantKey,
        TenantExportSource $source,
        array $columns,
        ?string $alias = null,
    ): Builder {
        $transformer = $this->transformer($node);

        if ($alias !== null && ! $transformer instanceof ConstrainsTenantExport) {
            $query = $connection->table($node->table, $alias);
            $this->constrainTenant($query, $node->table, $tenantKey, $alias);

            return $query;
        }

        $query = $connection->table($node->table)->select($columns);
        $this->constrainTenant($query, $node->table, $tenantKey);

        if ($transformer instanceof ConstrainsTenantExport) {
            $query = $transformer->exportable($query, $source->asOf);
        }

        // Keep the real source table name available to the transformer's filters.
        return $alias === null ? $query : $connection->table($query, $alias);
    }

    /**
     * Return one bounded global-reference ledger chunk.
     *
     * @param null|array<string, mixed> $cursor
     * @return list<array<string, mixed>>
     */
    protected function referenceRows(
        TenantTableNode $node,
        TenantGlobalReference $reference,
        string $tenantKey,
        TenantExportSource $source,
        ?array $cursor,
    ): array {
        $identityColumns = array_keys($reference->targetIdentityColumns);
        $records = $source->read(function (Connection $connection) use ($node, $reference, $tenantKey, $source, $cursor, $identityColumns): Collection {
            $query = $this->referenceQuery($connection, $node, $reference, $tenantKey, $source);
            $this->afterCursor(
                $query,
                array_map(
                    static fn (string $column): string => "target.{$column}",
                    $identityColumns,
                ),
                $cursor,
            );

            foreach ($identityColumns as $column) {
                $query->orderBy("target.{$column}");
            }

            return $query->limit($this->chunkSize())->get();
        });
        $rows = [];

        foreach ($records as $row) {
            $values = (array) $row;
            $identity = $this->exportAliases(
                $node->driver,
                $reference->targetIdentityColumns,
                $values,
                'identity_',
                $reference->label(),
            );
            $compatibility = $this->exportAliases(
                $node->driver,
                $reference->targetCompatibilityColumns,
                $values,
                'compatibility_',
                $reference->label() . ' compatibility',
            );
            $rows[] = $this->ledgerRow($identity, $compatibility);
        }

        return $rows;
    }

    /**
     * Return one bounded global-morph ledger chunk.
     *
     * @param null|array<string, mixed> $cursor
     * @return list<array<string, mixed>>
     */
    protected function morphRows(
        TenantTableNode $node,
        TenantGlobalMorph $morph,
        string $tenantKey,
        TenantExportSource $source,
        ?array $cursor,
    ): array {
        $records = $source->read(function (Connection $connection) use ($node, $morph, $tenantKey, $source, $cursor): Collection {
            $query = $this->morphQuery($connection, $node, $morph, $tenantKey, $source);
            $column = "target.{$morph->targetKey}";
            $this->afterCursor($query, [$column], $cursor);
            $query->orderBy($column);

            return $query->limit($this->chunkSize())->get();
        });
        $rows = [];

        foreach ($records as $row) {
            $values = (array) $row;
            $identity = $this->exportAliases(
                $node->driver,
                [$morph->targetKey => $morph->targetKeyMetadata],
                $values,
                'identity_',
                $morph->label(),
            );
            $compatibility = $this->exportAliases(
                $node->driver,
                $morph->targetCompatibilityColumns,
                $values,
                'compatibility_',
                $morph->label() . ' compatibility',
            );
            $rows[] = $this->ledgerRow($identity, $compatibility);
        }

        return $rows;
    }

    /**
     * Create the base query for one global reference.
     */
    protected function referenceQuery(
        Connection $connection,
        TenantTableNode $node,
        TenantGlobalReference $reference,
        string $tenantKey,
        TenantExportSource $source,
        bool $leftJoin = false,
    ): Builder {
        $query = $this->exportQuery($connection, $node, $tenantKey, $source, $reference->columns, 'source');
        $join = $leftJoin ? 'leftJoin' : 'join';
        $query->{$join}(
            "{$reference->foreignTable} as target",
            function ($join) use ($reference): void {
                foreach ($reference->columns as $index => $column) {
                    $join->on(
                        "source.{$column}",
                        '=',
                        "target.{$reference->foreignColumns[$index]}",
                    );
                }
            },
        );

        foreach ($reference->columns as $column) {
            $query->whereNotNull("source.{$column}");
        }

        $sourceColumns = array_flip($reference->foreignColumns);

        foreach (
            array_keys($reference->targetIdentityColumns) as $index => $column
        ) {
            $identityColumn = $leftJoin
                ? "source.{$reference->columns[$sourceColumns[$column]]}"
                : "target.{$column}";
            $query->addSelect(
                "{$identityColumn} as identity_{$index}",
            );
        }

        foreach (
            array_keys($reference->targetCompatibilityColumns) as $index => $column
        ) {
            $query->addSelect(
                "target.{$column} as compatibility_{$index}",
            );
        }

        return $query->distinct();
    }

    /**
     * Create the base query for one global morph.
     */
    protected function morphQuery(
        Connection $connection,
        TenantTableNode $node,
        TenantGlobalMorph $morph,
        string $tenantKey,
        TenantExportSource $source,
        bool $leftJoin = false,
    ): Builder {
        $query = $this->exportQuery($connection, $node, $tenantKey, $source, [$morph->typeColumn(), $morph->idColumn()], 'source');
        $join = $leftJoin ? 'leftJoin' : 'join';
        $query->{$join}(
            "{$morph->targetTable} as target",
            "source.{$morph->idColumn()}",
            '=',
            "target.{$morph->targetKey}",
        );
        $query->where(
            "source.{$morph->typeColumn()}",
            $morph->alias,
        )->whereNotNull("source.{$morph->idColumn()}");
        $identityColumn = $leftJoin
            ? "source.{$morph->idColumn()}"
            : "target.{$morph->targetKey}";
        $query->addSelect(
            "{$identityColumn} as identity_0",
        );

        foreach (
            array_keys($morph->targetCompatibilityColumns) as $index => $column
        ) {
            $query->addSelect(
                "target.{$column} as compatibility_{$index}",
            );
        }

        return $query->distinct();
    }

    /**
     * Refuse a global-reference row whose target is absent.
     */
    protected function ensureReferenceTargetsExist(
        TenantTableNode $node,
        TenantGlobalReference $reference,
        string $tenantKey,
        TenantExportSource $source,
    ): void {
        $first = array_key_first($reference->targetIdentityColumns);
        $missing = $source->read(fn (Connection $connection) => $this->referenceQuery(
            $connection,
            $node,
            $reference,
            $tenantKey,
            $source,
            true,
        )
            ->whereNull("target.{$first}")
            ->first());

        if ($missing !== null) {
            $identity = $this->exportAliases(
                $node->driver,
                $reference->targetIdentityColumns,
                (array) $missing,
                'identity_',
                $reference->label() . ' identity',
            );

            throw TenantDataOperationException::missingGlobalDependencyTarget(
                $reference->label(),
                json_encode(
                    $identity,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
                ),
            );
        }
    }

    /**
     * Refuse a global-morph row whose target is absent.
     */
    protected function ensureMorphTargetsExist(
        TenantTableNode $node,
        TenantGlobalMorph $morph,
        string $tenantKey,
        TenantExportSource $source,
    ): void {
        $missing = $source->read(fn (Connection $connection) => $this->morphQuery(
            $connection,
            $node,
            $morph,
            $tenantKey,
            $source,
            true,
        )
            ->whereNull("target.{$morph->targetKey}")
            ->first());

        if ($missing !== null) {
            $identity = $this->exportAliases(
                $node->driver,
                [$morph->targetKey => $morph->targetKeyMetadata],
                (array) $missing,
                'identity_',
                $morph->label() . ' identity',
            );

            throw TenantDataOperationException::missingGlobalDependencyTarget(
                $morph->label(),
                json_encode(
                    $identity,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
                ),
            );
        }
    }

    /**
     * Validate stored global morphs before producing their ledgers.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function validateMorphRows(
        string $tenantKey,
        TenantExportSource $source,
        array $nodes,
    ): void {
        $declarations = [];

        foreach ($nodes as $node) {
            if ($node->exportExcluded) {
                continue;
            }

            foreach ($node->globalMorphs as $morph) {
                $key = "{$morph->table}.{$morph->morph}";
                $declarations[$key]['node'] = $node;
                $declarations[$key]['morph'] = $morph;
                $declarations[$key]['aliases'][] = $morph->alias;
            }
        }

        foreach ($declarations as $declaration) {
            /** @var TenantTableNode $node */
            $node = $declaration['node'];
            /** @var TenantGlobalMorph $morph */
            $morph = $declaration['morph'];
            /** @var list<string> $aliases */
            $aliases = array_values(array_unique(
                $declaration['aliases'],
            ));
            $source->read(function (Connection $connection) use ($node, $tenantKey, $source, $morph, $aliases): void {
                $query = $this->exportQuery($connection, $node, $tenantKey, $source, [$morph->typeColumn()]);
                $halfNull = (clone $query)->where(
                    function (Builder $query) use ($morph): void {
                        $query
                            ->where(function (Builder $query) use ($morph): void {
                                $query->whereNull($morph->typeColumn())
                                    ->whereNotNull($morph->idColumn());
                            })
                            ->orWhere(function (Builder $query) use ($morph): void {
                                $query->whereNotNull($morph->typeColumn())
                                    ->whereNull($morph->idColumn());
                            });
                    },
                )
                    ->exists();

                if ($halfNull) {
                    throw MisconfigurationException::because(
                        "global morph [{$morph->table}.{$morph->morph}] contains a half-null type/key pair. Set both columns or clear both before exporting.",
                    );
                }

                $unknown = (clone $query)
                    ->select($morph->typeColumn())
                    ->whereNotNull($morph->typeColumn())
                    ->whereNotIn($morph->typeColumn(), $aliases)
                    ->value($morph->typeColumn());

                if ($unknown !== null) {
                    throw MisconfigurationException::because(
                        "global morph [{$morph->table}.{$morph->morph}] contains undeclared alias [{$unknown}]. Register that stable alias and target before exporting.",
                    );
                }
            });
        }
    }

    /**
     * Create one canonical dependency-ledger row.
     *
     * @param array<string, mixed> $identity
     * @param array<string, mixed> $compatibility
     * @return array{compatibility: null|array<string, mixed>, identity: array<string, mixed>}
     */
    protected function ledgerRow(
        array $identity,
        array $compatibility,
    ): array {
        return [
            'compatibility' => $compatibility === []
                ? null
                : $compatibility,
            'identity' => $identity,
        ];
    }

    /**
     * Export aliased query values through typed column metadata.
     *
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool}> $columns
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    protected function exportAliases(
        string $driver,
        array $columns,
        array $row,
        string $prefix,
        string $label,
    ): array {
        $values = [];

        foreach (array_keys($columns) as $index => $column) {
            $values[$column] = $row["{$prefix}{$index}"] ?? null;
        }

        return $this->codec->exportColumns(
            $driver,
            $columns,
            $values,
            $label,
        );
    }

    /**
     * Transform one canonical table row for archive export.
     *
     * @param array<string, mixed> $databaseRow
     * @return array<string, mixed>
     */
    protected function transformForExport(
        TenantTableNode $node,
        array $databaseRow,
    ): array {
        $canonical = $this->codec->export($node, $databaseRow);
        $transformer = $this->transformer($node);
        $transformed = $transformer?->export($canonical) ?? $canonical;

        if (array_is_list($transformed)) {
            $class = $node->transformer ?? 'none';

            throw MisconfigurationException::because(
                "table transformer [{$class}] for [{$node->table}] returned a list during export. Return one associative archive row.",
            );
        }

        foreach ($node->effectivePortableKey() as $column) {
            if (
                ! array_key_exists($column, $transformed)
                || $transformed[$column] !== $canonical[$column]
            ) {
                $class = $node->transformer ?? 'none';
                $columns = implode(
                    ', ',
                    $node->effectivePortableKey(),
                );

                throw MisconfigurationException::because(
                    "table transformer [{$class}] for [{$node->table}] must preserve portable key [{$columns}] exactly during export.",
                );
            }
        }

        return $transformed;
    }

    /**
     * Write one transformed table object.
     *
     * @param list<array<string, mixed>> $rows
     */
    protected function writeTableObject(
        Filesystem $disk,
        TenantArchivePath $path,
        string $operationUuid,
        string $groupIdentity,
        TenantTableNode $node,
        int $sequence,
        array $rows,
        ?TenantArchiveObjectHeader $previous,
    ): TenantArchiveObjectHeader {
        return $this->writeObject(
            $disk,
            $path,
            $operationUuid,
            $groupIdentity,
            TenantArchiveGroup::table($node->table),
            $sequence,
            $rows,
            $previous,
        );
    }

    /**
     * Write one temporary archive object.
     *
     * @param list<array<string, mixed>> $rows
     */
    protected function writeObject(
        Filesystem $disk,
        TenantArchivePath $path,
        string $operationUuid,
        string $groupIdentity,
        string $group,
        int $sequence,
        array $rows,
        ?TenantArchiveObjectHeader $previous,
    ): TenantArchiveObjectHeader {
        $object = TenantArchiveObject::create($group, $sequence);

        return $this->writer->write(
            disk: $disk,
            path: $path->temporaryObject(
                $operationUuid,
                $object->path,
            ),
            object: $object,
            operationUuid: $operationUuid,
            groupIdentity: $groupIdentity,
            rows: $rows,
            previous: $previous,
        );
    }

    /**
     * Read and verify one group's trailing object.
     *
     * @return array{
     *     header: TenantArchiveObjectHeader,
     *     row: array<string, mixed>
     * }
     */
    protected function readTail(
        Filesystem $disk,
        string $prefix,
        string $group,
        int $sequence,
        string $operationUuid,
        string $groupIdentity,
    ): array {
        $object = TenantArchiveObject::create($group, $sequence);

        return $this->reader->read(
            $disk,
            "{$prefix}/{$object->path}",
            $object,
            $operationUuid,
            $groupIdentity,
            function (
                TenantArchiveObjectHeader $header,
                mixed $stream,
            ) use ($object): array {
                $last = null;

                foreach (
                    $this->reader->rows($stream, $object->path) as $row
                ) {
                    $last = $row;
                }

                if ($last === null || $header->rowCount < 1) {
                    throw TenantImportException::invalidArchive(
                        "archive object [{$object->path}] is empty",
                    );
                }

                return ['header' => $header, 'row' => $last];
            },
        );
    }

    /**
     * Return the predecessor facts used to repair a table tail.
     *
     * @return array{
     *     0: null|TenantArchiveObjectHeader,
     *     1: null|array<string, mixed>
     * }
     */
    protected function tablePredecessor(
        Filesystem $disk,
        string $prefix,
        string $group,
        int $tail,
        string $operationUuid,
        string $groupIdentity,
        TenantTableNode $node,
    ): array {
        if ($tail === 1) {
            return [null, null];
        }

        $facts = $this->readTail(
            $disk,
            $prefix,
            $group,
            $tail - 1,
            $operationUuid,
            $groupIdentity,
        );

        return [
            $facts['header'],
            $this->portableKey(
                $node,
                $facts['row'],
                'archive predecessor',
            ),
        ];
    }

    /**
     * Return the predecessor facts used to repair a ledger tail.
     *
     * @return array{
     *     0: null|TenantArchiveObjectHeader,
     *     1: null|array<string, mixed>
     * }
     */
    protected function ledgerPredecessor(
        Filesystem $disk,
        string $prefix,
        string $group,
        int $tail,
        string $operationUuid,
        string $groupIdentity,
    ): array {
        if ($tail === 1) {
            return [null, null];
        }

        $facts = $this->readTail(
            $disk,
            $prefix,
            $group,
            $tail - 1,
            $operationUuid,
            $groupIdentity,
        );

        return [
            $facts['header'],
            $this->ledgerIdentity($facts['row'], $group),
        ];
    }

    /**
     * Delete an invalid temporary tail that has no source rows.
     */
    protected function deleteTemporaryTail(
        Filesystem $disk,
        string $prefix,
        string $group,
        int $tail,
    ): void {
        $object = TenantArchiveObject::create($group, $tail);

        if (! $disk->delete("{$prefix}/{$object->path}")) {
            throw new RuntimeException(
                "Unable to remove invalid temporary archive object [{$prefix}/{$object->path}].",
            );
        }
    }

    /**
     * Return an archive row's portable-key values in key order.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    protected function portableKey(
        TenantTableNode $node,
        array $row,
        string $source,
    ): array {
        $values = [];

        foreach ($node->effectivePortableKey() as $column) {
            if (! array_key_exists($column, $row)) {
                throw TenantImportException::invalidArchive(
                    "{$source} for [{$node->table}] is missing portable-key column [{$column}]",
                );
            }

            $values[$column] = $row[$column];
        }

        return $values;
    }

    /**
     * Return a ledger row's canonical identity.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    protected function ledgerIdentity(array $row, string $group): array
    {
        $identity = $row['identity'] ?? null;

        if (! is_array($identity) || array_is_list($identity)) {
            throw TenantImportException::invalidArchive(
                "dependency ledger [{$group}] has an invalid identity",
            );
        }

        return $identity;
    }

    /**
     * Apply one composite keyset cursor.
     *
     * @param list<string> $columns
     * @param null|array<string, mixed> $cursor
     */
    protected function afterCursor(
        Builder $query,
        array $columns,
        ?array $cursor,
    ): void {
        if ($cursor === null) {
            return;
        }

        $values = [];

        foreach ($columns as $column) {
            $name = str_contains($column, '.')
                ? substr($column, strrpos($column, '.') + 1)
                : $column;

            if (! array_key_exists($name, $cursor)) {
                throw TenantImportException::invalidArchive(
                    "archive cursor is missing portable field [{$name}]",
                );
            }

            $values[] = $cursor[$name];
        }

        $query->whereRowValues($columns, '>', $values);
    }

    /**
     * Constrain one owned table query to the target tenant.
     */
    protected function constrainTenant(
        Builder $query,
        string $table,
        string $tenantKey,
        ?string $alias = null,
    ): void {
        $qualifier = $alias === null ? '' : "{$alias}.";

        if ($table === $this->rootTable()) {
            $query->where(
                "{$qualifier}{$this->tenantModel()->getKeyName()}",
                $tenantKey,
            );

            return;
        }

        $query->where("{$qualifier}tenant_id", $tenantKey);
    }

    /**
     * Create the bounded candidate manifest from verified temporary tails.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function createCandidate(
        Filesystem $disk,
        string $tenantKey,
        CarbonImmutable $asOf,
        string $operationUuid,
        array $nodes,
        string $schemaFingerprint,
        string $sourceDriver,
        string $archiveIdentity,
        TenantArchivePath $path,
    ): TenantArchiveManifest {
        $prefix = $path->temporaryPrefix($operationUuid);
        $tables = [];
        $references = [];
        $morphs = [];

        foreach ($nodes as $node) {
            if ($node->exportExcluded) {
                continue;
            }

            $group = TenantArchiveGroup::table($node->table);
            [$rowCount, $objectCount] = $this->groupSummary(
                $disk,
                $prefix,
                $group,
                $operationUuid,
                TenantArchiveIdentity::group(
                    $archiveIdentity,
                    $group,
                    $node->archiveName,
                    $node->transformerVersion,
                ),
            );
            $tables[] = [
                'name' => $node->table,
                'portable_key' => $node->effectivePortableKey(),
                'transformer' => $node->archiveName,
                'transformer_version' => $node->transformerVersion,
                'row_count' => $rowCount,
                'object_count' => $objectCount,
            ];

            foreach ($node->globalReferences as $reference) {
                $descriptors = $this->codec->globalReferenceDescriptors(
                    $node,
                    $reference,
                );
                $group = TenantArchiveGroup::globalReference(
                    $reference->table,
                    $reference->columns,
                    $reference->foreignTable,
                    $reference->foreignColumns,
                );
                [$factCount, $objectCount] = $this->groupSummary(
                    $disk,
                    $prefix,
                    $group,
                    $operationUuid,
                    TenantArchiveIdentity::group(
                        $archiveIdentity,
                        $group,
                        null,
                        null,
                    ),
                );
                $references[] = [
                    'table' => $reference->table,
                    'columns' => $reference->columns,
                    'foreign_table' => $reference->foreignTable,
                    'foreign_columns' => $reference->foreignColumns,
                    'foreign_column_descriptors' => $descriptors['identity'],
                    'compatibility_column_descriptors' => $descriptors['compatibility'],
                    'fact_count' => $factCount,
                    'object_count' => $objectCount,
                ];
            }

            foreach ($node->globalMorphs as $morph) {
                $descriptors = $this->codec->globalMorphDescriptors(
                    $node,
                    $morph,
                );
                $group = TenantArchiveGroup::globalMorph(
                    $morph->table,
                    $morph->morph,
                    $morph->alias,
                );
                [$factCount, $objectCount] = $this->groupSummary(
                    $disk,
                    $prefix,
                    $group,
                    $operationUuid,
                    TenantArchiveIdentity::group(
                        $archiveIdentity,
                        $group,
                        null,
                        null,
                    ),
                );
                $morphs[] = [
                    'table' => $morph->table,
                    'morph' => $morph->morph,
                    'alias' => $morph->alias,
                    'target_table' => $morph->targetTable,
                    'target_key' => $morph->targetKey,
                    'target_key_descriptor' => $descriptors['identity'],
                    'compatibility_column_descriptors' => $descriptors['compatibility'],
                    'fact_count' => $factCount,
                    'object_count' => $objectCount,
                ];
            }
        }

        return new TenantArchiveManifest(
            operationUuid: $operationUuid,
            tenantKey: $tenantKey,
            exportedAt: $asOf->utc()
                ->format('Y-m-d\TH:i:s.u\Z'),
            schemaFingerprint: $schemaFingerprint,
            sourceDriver: $sourceDriver,
            rootTable: $this->rootTable(),
            tables: $tables,
            globalReferences: $references,
            globalMorphs: $morphs,
        );
    }

    /**
     * Return one completed temporary group's total and object count.
     *
     * @return array{0: int, 1: int}
     */
    protected function groupSummary(
        Filesystem $disk,
        string $prefix,
        string $group,
        string $operationUuid,
        string $groupIdentity,
    ): array {
        $tail = $this->tails->find($disk, $prefix, $group);

        if ($tail === 0) {
            return [0, 0];
        }

        $facts = $this->readTail(
            $disk,
            $prefix,
            $group,
            $tail,
            $operationUuid,
            $groupIdentity,
        );

        return [$facts['header']->cumulativeRowCount, $tail];
    }

    /**
     * Ensure a carried candidate still describes the current source schema.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function ensureCandidateIsCurrent(
        TenantArchiveManifest $manifest,
        array $nodes,
        string $diskName,
        TenantArchivePath $path,
    ): void {
        $archive = $this->archiveFacts($manifest->tenantKey, $nodes);

        if (
            $manifest->schemaFingerprint !== $archive['schema_fingerprint']
            || $manifest->sourceDriver !== $archive['source_driver']
            || $manifest->archiveIdentity !== $archive['identity']
            || $manifest->rootTable !== $this->rootTable()
        ) {
            throw TenantDataOperationException::invalidExportArchiveState(
                $manifest->operationUuid,
                $diskName,
                $path->prefix,
                'the export schema, source driver, root table, or archive identity changed while the export was running',
            );
        }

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
                $descriptors = $this->codec->globalReferenceDescriptors(
                    $node,
                    $reference,
                );
                ++$references;
                $manifest->ensureGlobalReferenceMatches(
                    $reference,
                    $descriptors['identity'],
                    $descriptors['compatibility'],
                );
            }

            foreach ($node->globalMorphs as $morph) {
                $descriptors = $this->codec->globalMorphDescriptors(
                    $node,
                    $morph,
                );
                ++$morphs;
                $manifest->ensureGlobalMorphMatches(
                    $morph,
                    $descriptors['identity'],
                    $descriptors['compatibility'],
                );
            }
        }

        if (
            count($manifest->tables) !== $tables
            || count($manifest->globalReferences) !== $references
            || count($manifest->globalMorphs) !== $morphs
        ) {
            throw TenantDataOperationException::invalidExportArchiveState(
                $manifest->operationUuid,
                $diskName,
                $path->prefix,
                'the export table or dependency declarations changed while the export was running',
            );
        }
    }

    /**
     * Return the current source representation's archive facts.
     *
     * @param list<TenantTableNode> $nodes
     * @return array{
     *     schema_fingerprint: string,
     *     source_driver: string,
     *     identity: string
     * }
     */
    protected function archiveFacts(string $tenantKey, array $nodes): array
    {
        $sourceDriver = $nodes[0]->driver;
        $schemaFingerprint = $this->fingerprint->fingerprint($nodes);

        return [
            'schema_fingerprint' => $schemaFingerprint,
            'source_driver' => $sourceDriver,
            'identity' => TenantArchiveIdentity::archive(
                $tenantKey,
                $schemaFingerprint,
                $sourceDriver,
            ),
        ];
    }

    /**
     * Require the authoritative tenant source to be archived.
     */
    protected function sourceTenant(string $tenantKey): Tenant
    {
        /** @var null|Tenant $tenant */
        $tenant = $this->tenantModel()
            ->newQuery()
            ->useWritePdo()
            ->whereKey($tenantKey)
            ->first();

        if ($tenant === null) {
            throw TenantNotFoundException::forKey($tenantKey);
        }

        if ($tenant->getTenantStatus() !== TenantStatus::Archived) {
            throw TenantDataOperationException::exportNotAllowed(
                $tenantKey,
                $tenant->getTenantStatus(),
            );
        }

        if ($tenant->purge_started_at !== null) {
            throw new TenantDataOperationException("Tenant [{$tenantKey}] cannot be exported after its purge has started.");
        }

        return $tenant;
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
     * Return the tenant root table.
     */
    protected function rootTable(): string
    {
        return $this->tenantModel()->getTable();
    }

    /**
     * Return the configured archive-object row count.
     */
    protected function chunkSize(): int
    {
        return $this->config->integer(
            'tenancy.data_operations.chunk_size',
        );
    }
}
