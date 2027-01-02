<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Export;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\JoinClause;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Contracts\ArchivesTenantFiles;
use Hypervel\Tenancy\Contracts\ConstrainsTenantExport;
use Hypervel\Tenancy\Contracts\TenantArchiveParticipant;
use Hypervel\Tenancy\Contracts\TenantTableTransformer;
use Hypervel\Tenancy\Contracts\UsesTenantExportOperation;
use Hypervel\Tenancy\Database\Archive\TenantArchiveDatasetChunk;
use Hypervel\Tenancy\Database\Archive\TenantArchiveDeliveryBudget;
use Hypervel\Tenancy\Database\Archive\TenantArchiveFile;
use Hypervel\Tenancy\Database\Archive\TenantArchiveFileTransfer;
use Hypervel\Tenancy\Database\Archive\TenantArchiveGroup;
use Hypervel\Tenancy\Database\Archive\TenantArchiveIdentity;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObject;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectHeader;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectReader;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectWriter;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\Archive\TenantArchiveRecord;
use Hypervel\Tenancy\Database\Archive\TenantArchiveResult;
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
use Hypervel\Tenancy\Exceptions\TenantArchiveFileReadException;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Exceptions\TenantNotFoundException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use LogicException;
use RuntimeException;

use function array_diff;
use function array_flip;
use function array_is_list;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_last;
use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function is_array;
use function json_encode;
use function max;

/**
 * @phpstan-import-type Participant from TenantArchiveManifest
 */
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
        protected TenantArchiveFileTransfer $files,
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
            ConnectionResolver::releaseIdleConnections();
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
     *
     * @param null|list<array{key: string, version: int}> $expectedParticipants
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
        ?array $expectedParticipants = null,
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
                    expectedParticipants: $expectedParticipants,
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
     *
     * @param null|list<array{key: string, version: int}> $expectedParticipants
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
        ?array $expectedParticipants,
    ): ExportDeliveryResult {
        $disk = $this->preflight->exportDisk($diskName);
        ConnectionResolver::releaseIdleConnections();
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

        $participants = $this->preflight->archiveParticipants();
        $versions = DataOperationPreflight::participantVersions($participants);
        if ($candidate !== null) {
            $expectedParticipants = array_map(static fn (array $entry): array => [
                'key' => $entry['key'], 'version' => $entry['version'],
            ], $candidate->participants);
        }
        if ($expectedParticipants !== null && $versions !== $expectedParticipants) {
            throw TenantDataOperationException::invalidExportArchiveState(
                $operationUuid,
                $diskName,
                $path->prefix,
                'the registered dataset participants or their versions changed during export',
            );
        }

        $nodes = $this->preflight->validateForExport();
        $tenant = $this->sourceTenant($tenantKey);

        if ($candidate !== null) {
            $this->ensureCandidateIsCurrent(
                $candidate,
                $nodes,
                $diskName,
                $path,
            );

            ConnectionResolver::releaseIdleConnections();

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

        $budget = new TenantArchiveDeliveryBudget($this->config);
        $writer = $this->connection();
        $replica = $commitId === null ? null : $this->database->connection($writer->getName() . '::read');
        $source = new TenantExportSource($asOf, $writer, $replica, $commitId);
        $archive = $this->archiveFacts($tenantKey, $nodes);

        foreach ($this->groups($nodes, $tenantKey, $source, $operationUuid) as [$group, $node, $dependency, $transformer]) {
            $identity = TenantArchiveIdentity::group(
                $archive['identity'],
                $group,
                $dependency === null ? $node->archiveName : null,
                $dependency === null ? $node->transformerVersion : null,
            );

            $this->produceGroup($disk, $path, $operationUuid, $identity, $group, $tenant, $source, $node, $dependency, $transformer, $budget);
            if ($budget->exhausted()) {
                return new ExportDeliveryResult(false);
            }
        }

        $summaries = [];
        foreach ($versions as $version) {
            $key = $version['key'];
            $summary = $this->produceDataset(
                $participants[$key],
                $key,
                $version['version'],
                $tenant,
                $disk,
                $diskName,
                $path,
                $operationUuid,
                $archive['identity'],
                $budget,
            );
            if ($summary instanceof ExportDeliveryResult) {
                return $summary;
            }
            $summaries[] = $summary;
        }

        ConnectionResolver::releaseIdleConnections();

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
                participants: $summaries,
            ),
        );
    }

    /**
     * Visit table and ledger groups in archive order.
     *
     * @param list<TenantTableNode> $nodes
     * @return iterable<array{string, TenantTableNode, null|TenantGlobalMorph|TenantGlobalReference, ?TenantTableTransformer}>
     */
    protected function groups(array $nodes, string $tenantKey, TenantExportSource $source, string $operationUuid): iterable
    {
        $filters = [];
        foreach ($nodes as $node) {
            if ($node->exportExcluded) {
                continue;
            }

            $transformer = $this->transformer($node, $operationUuid);
            if ($transformer instanceof ConstrainsTenantExport && ($node->globalReferences !== [] || $node->globalMorphs !== [])) {
                $filters[$node->table] = $transformer;
            }

            yield [TenantArchiveGroup::table($node->table), $node, null, $transformer];
        }

        $this->validateMorphRows($tenantKey, $source, $nodes, $filters);

        foreach ($nodes as $node) {
            if ($node->exportExcluded) {
                continue;
            }

            foreach ($node->globalReferences as $reference) {
                $filter = $filters[$node->table] ?? null;
                $this->ensureReferenceTargetsExist($node, $reference, $tenantKey, $source, $filter);
                $group = TenantArchiveGroup::globalReference(
                    $reference->table,
                    $reference->columns,
                    $reference->foreignTable,
                    $reference->foreignColumns,
                );
                yield [$group, $node, $reference, $filter];
            }
        }

        foreach ($nodes as $node) {
            if ($node->exportExcluded) {
                continue;
            }

            foreach ($node->globalMorphs as $morph) {
                $filter = $filters[$node->table] ?? null;
                $this->ensureMorphTargetsExist($node, $morph, $tenantKey, $source, $filter);
                yield [TenantArchiveGroup::globalMorph($morph->table, $morph->morph, $morph->alias), $node, $morph, $filter];
            }
        }
    }

    /**
     * Commit each dataset cursor only after its payload and descriptor are durable.
     *
     * @return ExportDeliveryResult|Participant
     */
    private function produceDataset(
        TenantArchiveParticipant $participant,
        string $key,
        int $version,
        Tenant $tenant,
        Filesystem $disk,
        string $diskName,
        TenantArchivePath $path,
        string $operationUuid,
        string $archiveIdentity,
        TenantArchiveDeliveryBudget $budget,
    ): array|ExportDeliveryResult {
        $group = TenantArchiveGroup::participant($key);
        $identity = TenantArchiveIdentity::group($archiveIdentity, $group, $key, (string) $version);
        $prefix = $path->temporaryPrefix($operationUuid);
        [$previous, $resume, $originalTail] = $this->resumeGroup(
            $disk,
            $prefix,
            $group,
            $operationUuid,
            $identity,
            function (TenantArchiveObjectHeader $header, mixed $stream, string $objectPath): array {
                $row = $this->reader->datasetRecord($stream, $objectPath, $header)->row;

                return [$row['cursor'], $row['largest_file_bytes']];
            },
        );
        [$cursor, $largest] = $resume ?? [null, 0];

        $active = true;
        $write = function (TenantArchiveDatasetChunk $chunk) use (
            &$active,
            &$cursor,
            &$previous,
            &$largest,
            $budget,
            $key,
            $path,
            $operationUuid,
            $disk,
            $diskName,
            $identity,
            $group,
        ): bool {
            // @phpstan-ignore booleanNot.alwaysFalse (The finally block revokes a retained callback through this reference.)
            if (! $active || $budget->exhausted()) {
                throw new LogicException("The writer for dataset [{$key}] is no longer available.");
            }
            if ($chunk->cursor === $cursor) {
                throw MisconfigurationException::because("Dataset [{$key}] must advance its cursor after each chunk.");
            }

            $sequence = ($previous->sequence ?? 0) + 1;
            $target = TenantArchivePath::dataset($operationUuid, $key, $sequence);
            ConnectionResolver::releaseIdleConnections();
            $file = $chunk->file !== null
                ? $this->files->capture($chunk->file, $disk, $path->finalObject($target))
                // @phpstan-ignore argument.type (a chunk has a file or its contents)
                : $this->files->captureStream($chunk->contents, $disk, $diskName, $path, $target);
            $maximum = max($largest, $file->size);
            $record = new TenantArchiveRecord([
                'cursor' => $chunk->cursor,
                'metadata' => $chunk->metadata,
                'largest_file_bytes' => $maximum,
            ], [$file]);
            $previous = $this->writeObject($disk, $path, $operationUuid, $identity, $group, $sequence, [$record], $previous);
            $cursor = $chunk->cursor;
            $largest = $maximum;
            $budget->consume($previous->rowBytes + $previous->fileBytes);

            return ! $budget->exhausted();
        };

        try {
            $result = $this->tenancy->forTenant($tenant, static fn (): TenantArchiveResult => $participant->export($tenant, $operationUuid, $cursor, $write));
        } finally {
            $active = false;
        }

        if ($budget->exhausted() || ! $result->completed) {
            return new ExportDeliveryResult(false, blockedBy: ! $budget->exhausted() && $result->blocked ? "participant:{$key}" : null);
        }

        $count = $previous->sequence ?? 0;
        if ($count < $originalTail) {
            $this->deleteTemporaryTail($disk, $prefix, $group, $originalTail);
        }

        return [
            'key' => $key,
            'version' => $version,
            'metadata' => $result->metadata,
            'object_count' => $count,
            'file_bytes' => $previous->cumulativeFileBytes ?? 0,
            'largest_file_bytes' => $largest,
        ];
    }

    /**
     * Resume from the last verified object, replacing only an unfinished tail.
     */
    protected function produceGroup(
        Filesystem $disk,
        TenantArchivePath $path,
        string $operationUuid,
        string $groupIdentity,
        string $group,
        Tenant $tenant,
        TenantExportSource $source,
        TenantTableNode $node,
        TenantGlobalReference|TenantGlobalMorph|null $dependency,
        ?TenantTableTransformer $transformer,
        TenantArchiveDeliveryBudget $budget,
    ): void {
        $prefix = $path->temporaryPrefix($operationUuid);
        $archivesFiles = $dependency === null && $node->archivesFiles;
        [$previous, $cursor, $originalTail] = $this->resumeGroup(
            $disk,
            $prefix,
            $group,
            $operationUuid,
            $groupIdentity,
            function (TenantArchiveObjectHeader $header, mixed $stream, string $objectPath) use ($node, $dependency, $archivesFiles, $group): array {
                $row = $this->lastRow($header, $stream, $objectPath, $archivesFiles);

                return $dependency === null
                    ? $this->portableKey($node, $row, 'archive tail')
                    : $this->ledgerIdentity($row, $group);
            },
        );
        $tail = $previous->sequence ?? 0;

        $chunkSize = $this->chunkSize();
        $chunkBytes = $this->config->integer('tenancy.data_operations.chunk_bytes');
        $restarted = false;
        while (true) {
            $rows = $this->groupRows($node, $dependency, $tenant->getTenantKey(), $source, $chunkSize, $chunkBytes, $cursor, $transformer);
            $chunks = $this->chunks($rows, $chunkSize, $chunkBytes);
            if ($dependency === null && $transformer instanceof ArchivesTenantFiles) {
                $chunks = $this->fileChunks($chunks, $tenant, $transformer, $node, $disk, $path, $operationUuid, $chunkBytes);
            }

            try {
                foreach ($chunks as $chunk) {
                    ConnectionResolver::releaseIdleConnections();
                    $previous = $this->writeObject($disk, $path, $operationUuid, $groupIdentity, $group, $tail + 1, $chunk, $previous);
                    ++$tail;
                    if ($archivesFiles && ($last = array_last($chunk)) instanceof TenantArchiveRecord) {
                        $cursor = $this->portableKey($node, $last->row, 'file owner');
                    }
                    unset($chunk, $last);
                    $budget->consume($previous->rowBytes + $previous->fileBytes);
                    if ($budget->exhausted()) {
                        return;
                    }
                }
                break;
            } catch (TenantArchiveFileReadException $exception) {
                if ($restarted) {
                    throw $exception;
                }
                // Retention may have removed a row that a caught-up replica still returns.
                // Re-plan from the last verified key, keeping its sequence and remaining budget.
                unset($chunks, $rows, $exception);
                $restarted = true;
                $source = new TenantExportSource($source->asOf, $this->connection(), null, null);
                $transformer = $this->transformer($node, $operationUuid);
            }
        }

        if ($tail < $originalTail) {
            $this->deleteTemporaryTail($disk, $prefix, $group, $originalTail);
        }
    }

    /**
     * Apply the actual byte target after projection, even when the database row was small.
     *
     * @param iterable<array<string, mixed>> $rows
     * @return iterable<list<array<string, mixed>>>
     */
    protected function chunks(iterable $rows, int $chunkSize, int $chunkBytes): iterable
    {
        $chunk = [];
        $bytes = 0;
        foreach ($rows as $row) {
            $size = TenantArchiveRowCodec::rowBytes($row);
            if ($chunk !== [] && $size > $chunkBytes - $bytes) {
                yield $chunk;
                $chunk = [];
                $bytes = 0;
            }

            $chunk[] = $row;
            $bytes += $size;
            if ($bytes >= $chunkBytes || count($chunk) === $chunkSize) {
                yield $chunk;
                $chunk = [];
                $bytes = 0;
            }
        }

        if ($chunk !== []) {
            yield $chunk;
        }
    }

    /**
     * Size a bounded window, then copy only the files belonging to the next object.
     *
     * @param iterable<list<array<string, mixed>>> $windows
     * @param ArchivesTenantFiles<mixed> $transformer
     * @return iterable<list<TenantArchiveRecord>>
     */
    private function fileChunks(
        iterable $windows,
        Tenant $tenant,
        ArchivesTenantFiles $transformer,
        TenantTableNode $node,
        Filesystem $disk,
        TenantArchivePath $path,
        string $operationUuid,
        int $chunkBytes,
    ): iterable {
        $group = TenantArchiveGroup::table($node->table);
        foreach ($windows as $rows) {
            $records = $this->tenancy->forTenant($tenant, function () use ($rows, $transformer): array {
                $records = [];
                foreach ($rows as $row) {
                    $records[] = new TenantArchiveRecord($row, $transformer->files($row));
                }

                return $this->files->resolveSizes($records);
            });

            $chunk = [];
            $bytes = 0;
            foreach ($records as $record) {
                $size = $record->fileBytes();
                if ($chunk !== [] && ($bytes >= $chunkBytes || $size > $chunkBytes - $bytes)) {
                    yield $this->captureFiles($tenant, $chunk, $node, $disk, $path, $operationUuid, $group);
                    $chunk = [];
                    $bytes = 0;
                }
                $chunk[] = $record;
                $bytes += $size;
            }
            if ($chunk !== []) {
                yield $this->captureFiles($tenant, $chunk, $node, $disk, $path, $operationUuid, $group);
            }
            unset($chunk, $records, $rows, $record);
        }
    }

    /**
     * Publish file bytes before the corresponding temporary descriptor.
     *
     * @param list<TenantArchiveRecord> $records
     * @return list<TenantArchiveRecord>
     */
    private function captureFiles(
        Tenant $tenant,
        array $records,
        TenantTableNode $node,
        Filesystem $disk,
        TenantArchivePath $path,
        string $operationUuid,
        string $group,
    ): array {
        $operations = [];
        foreach ($records as $record) {
            $key = $this->portableKey($node, $record->row, 'file owner');
            foreach ($record->files as $file) {
                $target = $path->file($operationUuid, $group, $key, $file->name);
                $operations[] = fn (): TenantArchiveFile => $this->files->capture($file, $disk, $target);
            }
        }

        $captured = $this->tenancy->forTenant($tenant, fn (): array => $this->files->transfer($operations));
        $offset = 0;
        foreach ($records as $index => $record) {
            $count = count($record->files);
            if ($count !== 0) {
                $records[$index] = new TenantArchiveRecord($record->row, array_slice($captured, $offset, $count));
                $offset += $count;
            }
        }

        return $records;
    }

    /**
     * Project bounded table and dependency reads into their archive representation.
     *
     * @param null|array<string, mixed> $cursor
     * @return iterable<array<string, mixed>>
     */
    protected function groupRows(
        TenantTableNode $node,
        TenantGlobalReference|TenantGlobalMorph|null $dependency,
        string $tenantKey,
        TenantExportSource $source,
        int $chunkSize,
        int $chunkBytes,
        ?array $cursor,
        ?TenantTableTransformer $transformer,
    ): iterable {
        if ($dependency === null) {
            $columns = array_keys($node->columns);
            $keys = $node->table === $this->rootTable() ? [] : array_values(array_diff($node->effectivePortableKey(), ['tenant_id']));
            $query = new TenantExportQuery(
                fn (Connection $connection): Builder => $this->exportQuery($connection, $node, $tenantKey, $source, $transformer, $columns),
                $keys,
                $chunkSize,
                $chunkBytes,
                $this->codec,
                $this->connection(),
                $node->table,
                [$node->columns],
            );
            $after = $cursor === null ? null : array_map(static fn (string $key): mixed => $cursor[$key], $keys);
            foreach ($query->rows($source, $after) as $row) {
                yield $this->transformForExport($node, $row, $transformer);
            }

            return;
        }

        $identity = $dependency instanceof TenantGlobalReference
            ? $dependency->targetIdentityColumns
            : [$dependency->targetKey => $dependency->targetKeyMetadata];
        $keys = array_keys($identity);
        $label = $dependency->label();
        $query = new TenantExportQuery(
            fn (Connection $connection): Builder => $dependency instanceof TenantGlobalReference
                ? $this->referenceQuery($connection, $node, $dependency, $tenantKey, $source, $transformer)
                : $this->morphQuery($connection, $node, $dependency, $tenantKey, $source, $transformer),
            array_map(static fn (string $key): string => "target.{$key}", $keys),
            $chunkSize,
            $chunkBytes,
            $this->codec,
            $this->connection(),
            $label,
            [$identity, $dependency->targetCompatibilityColumns],
            'target.',
        );
        $after = null;
        if ($cursor !== null) {
            $after = [];
            foreach ($keys as $column) {
                $after[] = $cursor[$column] ?? throw TenantImportException::invalidArchive(
                    "archive cursor is missing portable field [{$column}]",
                );
            }
        }
        foreach ($query->rows($source, $after) as $row) {
            yield $this->ledgerRow(
                $this->exportAliases($node->driver, $identity, $row, 'identity_', $label),
                $this->exportAliases($node->driver, $dependency->targetCompatibilityColumns, $row, 'compatibility_', "{$label} compatibility"),
            );
        }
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
        ?TenantTableTransformer $transformer,
        array $columns,
        ?string $alias = null,
    ): Builder {
        if ($alias !== null && ! $transformer instanceof ConstrainsTenantExport) {
            $query = $connection->table($node->table, $alias);
            $this->constrainTenant($query, $node->table, $tenantKey, $alias);

            return $query;
        }

        $query = $connection->table($node->table)->select($columns);

        if ($transformer instanceof ConstrainsTenantExport) {
            $query = $transformer->exportable($query, $source->asOf);
            // Group the filter as Eloquent groups a scope. An OR must not
            // bypass ownership or a later page boundary. Bindings stay in place.
            if ($query->wheres !== []) {
                $filter = $query->forNestedWhere();
                $filter->wheres = $query->wheres;
                $query->wheres = [['type' => 'Nested', 'query' => $filter, 'boolean' => 'and']];
            }
        }
        $this->constrainTenant($query, $node->table, $tenantKey, $node->table);

        // Keep the real source table name available to the transformer's filters.
        return $alias === null ? $query : $connection->table($query, $alias);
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
        ?TenantTableTransformer $filter,
        bool $leftJoin = false,
    ): Builder {
        $query = $this->exportQuery($connection, $node, $tenantKey, $source, $filter, $reference->columns, 'source');
        $join = $leftJoin ? 'leftJoin' : 'join';
        $query->{$join}(
            "{$reference->foreignTable} as target",
            static function (JoinClause $join) use ($reference, $node): void {
                foreach ($reference->columns as $index => $column) {
                    // SQLite FK equality uses the parent's collation and affinity.
                    // Unary plus removes the child's affinity without casting it.
                    $child = "source.{$column}";
                    if ($node->driver === 'sqlite') {
                        $child = $join->raw('+' . $join->getGrammar()->wrap($child));
                    }
                    $join->on("target.{$reference->foreignColumns[$index]}", '=', $child);
                }
            },
        );

        foreach ($reference->columns as $column) {
            $query->whereNotNull("source.{$column}");
        }

        $sourceColumns = array_flip($reference->foreignColumns);
        $keys = [];

        foreach (
            array_keys($reference->targetIdentityColumns) as $index => $column
        ) {
            $identityColumn = $leftJoin
                ? "source.{$reference->columns[$sourceColumns[$column]]}"
                : "target.{$column}";
            $keys[] = $identityColumn;
            $query->addSelect(
                "{$identityColumn} as identity_{$index}",
            );
        }

        if ($leftJoin) {
            return $query;
        }

        foreach (array_keys($reference->targetCompatibilityColumns) as $index => $column) {
            $query->addSelect(
                "target.{$column} as compatibility_{$index}",
            );
        }

        // PostgreSQL cannot compare plain JSON compatibility fields for DISTINCT.
        return $query->distinct($keys);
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
        ?TenantTableTransformer $filter,
        bool $leftJoin = false,
    ): Builder {
        $query = $this->exportQuery($connection, $node, $tenantKey, $source, $filter, [$morph->typeColumn(), $morph->idColumn()], 'source');
        $join = $leftJoin ? 'leftJoin' : 'join';
        $query->{$join}(
            "{$morph->targetTable} as target",
            "target.{$morph->targetKey}",
            '=',
            "source.{$morph->idColumn()}",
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

        if ($leftJoin) {
            return $query;
        }

        foreach (array_keys($morph->targetCompatibilityColumns) as $index => $column) {
            $query->addSelect(
                "target.{$column} as compatibility_{$index}",
            );
        }

        return $query->distinct([$identityColumn]);
    }

    /**
     * Refuse a global-reference row whose target is absent.
     */
    protected function ensureReferenceTargetsExist(
        TenantTableNode $node,
        TenantGlobalReference $reference,
        string $tenantKey,
        TenantExportSource $source,
        ?TenantTableTransformer $filter,
    ): void {
        $first = array_key_first($reference->targetIdentityColumns);
        $missing = $source->read(fn (Connection $connection) => $this->referenceQuery(
            $connection,
            $node,
            $reference,
            $tenantKey,
            $source,
            $filter,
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
        ?TenantTableTransformer $filter,
    ): void {
        $missing = $source->read(fn (Connection $connection) => $this->morphQuery(
            $connection,
            $node,
            $morph,
            $tenantKey,
            $source,
            $filter,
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
     * @param array<string, ConstrainsTenantExport&TenantTableTransformer> $filters
     */
    protected function validateMorphRows(
        string $tenantKey,
        TenantExportSource $source,
        array $nodes,
        array $filters,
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
            $filter = $filters[$node->table] ?? null;
            $source->read(function (Connection $connection) use ($node, $tenantKey, $source, $morph, $aliases, $filter): void {
                $query = $this->exportQuery($connection, $node, $tenantKey, $source, $filter, [$morph->typeColumn()]);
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
        ?TenantTableTransformer $transformer,
    ): array {
        $canonical = $this->codec->export($node, $databaseRow);
        if ($transformer === null) {
            return $canonical;
        }
        $transformed = $transformer->export($canonical);

        if (array_is_list($transformed)) {
            $class = $node->transformer ?? 'none';

            throw MisconfigurationException::because(
                "table transformer [{$class}] for [{$node->table}] returned a list during export. Return one associative archive row.",
            );
        }

        $this->codec->ensureIdentityIsPreserved($node, $canonical, $transformed, 'export');

        return $transformed;
    }

    /**
     * Write one temporary archive object.
     *
     * @param list<array<string, mixed>|TenantArchiveRecord> $rows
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
     * Resume from the tail, or its predecessor if the last write was interrupted.
     *
     * @template TCursor of array
     * @param Closure(TenantArchiveObjectHeader, resource, string): TCursor $resume
     * @return array{?TenantArchiveObjectHeader, null|TCursor, int}
     */
    private function resumeGroup(
        Filesystem $disk,
        string $prefix,
        string $group,
        string $operationUuid,
        string $groupIdentity,
        Closure $resume,
    ): array {
        ConnectionResolver::releaseIdleConnections();
        $tail = $this->tails->find($disk, $prefix, $group);
        for ($sequence = $tail; $sequence > 0; --$sequence) {
            $object = TenantArchiveObject::create($group, $sequence);
            try {
                return $this->reader->read(
                    $disk,
                    "{$prefix}/{$object->path}",
                    $object,
                    $operationUuid,
                    $groupIdentity,
                    static fn (TenantArchiveObjectHeader $header, mixed $stream): array => [
                        $header, $resume($header, $stream, $object->path), $tail,
                    ],
                );
            } catch (TenantImportException $exception) {
                if ($sequence !== $tail) {
                    throw $exception;
                }
            }
        }

        return [null, null, $tail];
    }

    /**
     * Decode the cursor row while validating every record in the trailing object.
     *
     * @param resource $stream
     * @return array<string, mixed>
     */
    private function lastRow(TenantArchiveObjectHeader $header, mixed $stream, string $path, bool $archivesFiles): array
    {
        $rows = $archivesFiles
            ? $this->reader->records($stream, $path, $header)
            : $this->reader->rows($stream, $path);
        foreach ($rows as $row) {
            $last = $row instanceof TenantArchiveRecord ? $row->row : $row;
        }

        return $last ?? throw TenantImportException::invalidArchive("archive object [{$path}] is empty");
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
     * @param list<Participant> $participants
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
        array $participants,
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
            [$rowCount, $objectCount, $largest, $fileBytes, $fileCount] = $this->groupSummary(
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
                $node->archivesFiles,
            );
            $tables[] = [
                'name' => $node->table,
                'portable_key' => $node->effectivePortableKey(),
                'transformer' => $node->archiveName,
                'transformer_version' => $node->transformerVersion,
                'row_count' => $rowCount,
                'object_count' => $objectCount,
                'largest_row_bytes' => $largest,
                'file_bytes' => $fileBytes,
                'file_count' => $fileCount,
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
                [$factCount, $objectCount, $largest] = $this->groupSummary(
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
                    'largest_row_bytes' => $largest,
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
                [$factCount, $objectCount, $largest] = $this->groupSummary(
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
                    'largest_row_bytes' => $largest,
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
            participants: $participants,
        );
    }

    /**
     * Return row, object and attachment totals from a verified tail.
     *
     * @return array{int, int, int, int, int}
     */
    protected function groupSummary(
        Filesystem $disk,
        string $prefix,
        string $group,
        string $operationUuid,
        string $groupIdentity,
        bool $archivesFiles = false,
    ): array {
        $tail = $this->tails->find($disk, $prefix, $group);

        if ($tail === 0) {
            return [0, 0, 0, 0, 0];
        }

        $object = TenantArchiveObject::create($group, $tail);
        $header = $this->reader->read(
            $disk,
            "{$prefix}/{$object->path}",
            $object,
            $operationUuid,
            $groupIdentity,
            function (TenantArchiveObjectHeader $header, mixed $stream) use ($object, $archivesFiles): TenantArchiveObjectHeader {
                $this->lastRow($header, $stream, $object->path, $archivesFiles);

                return $header;
            },
        );

        return [$header->cumulativeRowCount, $tail, $header->largestRowBytes, $header->cumulativeFileBytes, $header->cumulativeFileCount];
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
                $node->archivesFiles,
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
            ->requireWriter()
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
     * Resolve a table transformer for this export without changing the shared instance.
     */
    protected function transformer(
        TenantTableNode $node,
        string $operationUuid,
    ): ?TenantTableTransformer {
        if ($node->transformer === null) {
            return null;
        }

        $transformer = $this->container->make($node->transformer);

        return $transformer instanceof UsesTenantExportOperation ? $transformer->forExport($operationUuid) : $transformer;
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
