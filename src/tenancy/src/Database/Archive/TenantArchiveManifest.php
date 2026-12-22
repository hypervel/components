<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Graph\TenantGlobalMorph;
use Hypervel\Tenancy\Database\Graph\TenantGlobalReference;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Models\Tenant;
use JsonException;

use function array_all;
use function array_any;
use function array_column;
use function array_find;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_unique;
use function array_values;
use function count;
use function hash;
use function hash_equals;
use function in_array;
use function intdiv;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function preg_match;
use function sort;
use function strcmp;
use function trim;

/**
 * @phpstan-type Participant array{key: string, version: int, metadata: array<string, mixed>, object_count: int, file_bytes: int, largest_file_bytes: int}
 */
final readonly class TenantArchiveManifest
{
    public const int FORMAT_VERSION = 2;

    /**
     * Deterministic identity of the archive's source representation.
     */
    public string $archiveIdentity;

    /**
     * Create a tenant archive manifest.
     *
     * @param list<array{
     *     name: string,
     *     portable_key: list<string>,
     *     transformer: null|string,
     *     transformer_version: null|string,
     *     row_count: int,
     *     object_count: int,
     *     largest_row_bytes: int,
     *     file_bytes: int,
     *     file_count: int
     * }> $tables
     * @param list<array{
     *     table: string,
     *     columns: list<string>,
     *     foreign_table: string,
     *     foreign_columns: list<string>,
     *     foreign_column_descriptors: list<array{name: string, kind: string, nullable: bool}>,
     *     compatibility_column_descriptors: list<array{name: string, kind: string, nullable: bool}>,
     *     fact_count: int,
     *     object_count: int,
     *     largest_row_bytes: int
     * }> $globalReferences
     * @param list<array{
     *     table: string,
     *     morph: string,
     *     alias: string,
     *     target_table: string,
     *     target_key: string,
     *     target_key_descriptor: array{name: string, kind: string, nullable: bool},
     *     compatibility_column_descriptors: list<array{name: string, kind: string, nullable: bool}>,
     *     fact_count: int,
     *     object_count: int,
     *     largest_row_bytes: int
     * }> $globalMorphs
     * @param list<Participant> $participants
     */
    public function __construct(
        public string $operationUuid,
        public string $tenantKey,
        public string $exportedAt,
        public string $schemaFingerprint,
        public string $sourceDriver,
        public string $rootTable,
        public array $tables,
        public array $globalReferences = [],
        public array $globalMorphs = [],
        public array $participants = [],
    ) {
        if (! Str::isUuid($operationUuid)) {
            throw TenantImportException::invalidArchive(
                'operation_uuid must be a UUID',
            );
        }

        if (! Tenant::isCanonicalKey($tenantKey)) {
            throw TenantImportException::invalidArchive(
                'tenant_key must be the canonical landlord key or a lowercase UUIDv7',
            );
        }

        if (! preg_match('/^[a-f0-9]{32}$/D', $schemaFingerprint)) {
            throw TenantImportException::invalidArchive(
                'schema_fingerprint must be a lowercase xxh128 checksum',
            );
        }

        if ($sourceDriver === '') {
            throw TenantImportException::invalidArchive(
                'source_driver must be a non-empty string',
            );
        }

        if ($rootTable === '') {
            throw TenantImportException::invalidArchive(
                'root_table must be a non-empty table name',
            );
        }

        $this->archiveIdentity = TenantArchiveIdentity::archive(
            $tenantKey,
            $schemaFingerprint,
            $sourceDriver,
        );

        $this->validateTables($tables);
        $this->validateGlobalReferences($globalReferences);
        $this->validateGlobalMorphs($globalMorphs);
        $this->validateParticipants($participants);
    }

    /**
     * Decode and validate a manifest.
     */
    public static function fromJson(string $json): self
    {
        try {
            $manifest = json_decode(
                $json,
                true,
                flags: JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $exception) {
            throw TenantImportException::invalidArchive(
                "manifest.json is not valid JSON ({$exception->getMessage()})",
            );
        }

        if (! is_array($manifest)) {
            throw TenantImportException::invalidArchive(
                'manifest.json must contain an object',
            );
        }

        if (($manifest['format_version'] ?? null) !== self::FORMAT_VERSION) {
            throw TenantImportException::invalidArchive(
                'manifest.json uses an unsupported format_version',
            );
        }

        $decoded = new self(
            operationUuid: self::string($manifest, 'operation_uuid'),
            tenantKey: self::string($manifest, 'tenant_key'),
            exportedAt: self::string($manifest, 'exported_at'),
            schemaFingerprint: self::string(
                $manifest,
                'schema_fingerprint',
            ),
            sourceDriver: self::string($manifest, 'source_driver'),
            rootTable: self::string($manifest, 'root_table'),
            tables: self::list($manifest, 'tables'),
            globalReferences: self::list(
                $manifest,
                'global_references',
            ),
            globalMorphs: self::list($manifest, 'global_morphs'),
            participants: self::list($manifest, 'participants'),
        );

        if (! hash_equals(
            $decoded->archiveIdentity,
            self::string($manifest, 'archive_identity'),
        )) {
            throw TenantImportException::invalidArchive(
                'manifest.json has an invalid archive_identity',
            );
        }

        return $decoded;
    }

    /**
     * Encode the manifest as deterministic JSON.
     */
    public function toJson(): string
    {
        return json_encode([
            'format_version' => self::FORMAT_VERSION,
            'operation_uuid' => $this->operationUuid,
            'tenant_key' => $this->tenantKey,
            'exported_at' => $this->exportedAt,
            'schema_fingerprint' => $this->schemaFingerprint,
            'source_driver' => $this->sourceDriver,
            'archive_identity' => $this->archiveIdentity,
            'root_table' => $this->rootTable,
            'tables' => $this->tables,
            'global_references' => $this->globalReferences,
            'global_morphs' => $this->globalMorphs,
            'participants' => $this->participants,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Return the exact manifest identity.
     */
    public function hash(): string
    {
        return hash('xxh128', $this->toJson());
    }

    /**
     * Determine whether any table includes file attachments, even empty ones.
     */
    public function hasFiles(): bool
    {
        return array_any($this->tables, static fn (array $table): bool => $table['file_count'] > 0);
    }

    /**
     * Determine whether any participant exported a chunk, even an empty file.
     */
    public function hasDatasetChunks(): bool
    {
        return array_any($this->participants, static fn (array $entry): bool => $entry['object_count'] > 0);
    }

    /**
     * Return the source version and summary for one dataset.
     *
     * @return Participant
     */
    public function participantOrFail(string $key): array
    {
        return array_find($this->participants, static fn (array $entry): bool => $entry['key'] === $key)
            ?? throw TenantImportException::invalidArchive("missing dataset [{$key}]");
    }

    /**
     * Return one table entry by name.
     *
     * @return null|array{
     *     name: string,
     *     portable_key: list<string>,
     *     transformer: null|string,
     *     transformer_version: null|string,
     *     row_count: int,
     *     object_count: int,
     *     largest_row_bytes: int,
     *     file_bytes: int,
     *     file_count: int
     * }
     */
    private function table(string $name): ?array
    {
        foreach ($this->tables as $table) {
            if ($table['name'] === $name) {
                return $table;
            }
        }

        return null;
    }

    /**
     * Return one required table entry by name.
     *
     * @return array{
     *     name: string,
     *     portable_key: list<string>,
     *     transformer: null|string,
     *     transformer_version: null|string,
     *     row_count: int,
     *     object_count: int,
     *     largest_row_bytes: int,
     *     file_bytes: int,
     *     file_count: int
     * }
     */
    public function tableOrFail(string $name): array
    {
        $table = $this->table($name);

        if ($table === null) {
            throw TenantImportException::invalidArchive(
                "table [{$name}] is absent from manifest.json",
            );
        }

        return $table;
    }

    /**
     * Ensure one table uses the archive's exact portable key.
     *
     * @param list<string> $portableKey
     */
    public function ensureTablePortableKeyMatches(
        string $name,
        array $portableKey,
    ): void {
        $table = $this->tableOrFail($name);

        if ($table['portable_key'] !== $portableKey) {
            throw TenantImportException::invalidArchive(
                "table [{$name}] has a different portable key. Align its table policy with the archive, or export a new archive from the current schema.",
            );
        }
    }

    /**
     * Ensure one table uses the archive's exact projection contract.
     */
    public function ensureTableProjectionMatches(
        string $name,
        ?string $transformer,
        ?string $transformerVersion,
        bool $archivesFiles = false,
    ): void {
        $table = $this->tableOrFail($name);

        if (
            $table['transformer'] !== $transformer
            || $table['transformer_version'] !== $transformerVersion
            || (! $archivesFiles && $table['file_count'] !== 0)
        ) {
            throw TenantImportException::invalidArchive(
                "table [{$name}] has a different archive projection. Match the archive name and transformer version for the same projection, or export a new archive after changing its behavior.",
            );
        }
    }

    /**
     * Return one table's deterministic group identity.
     */
    private function tableGroupIdentity(string $name): ?string
    {
        $table = $this->table($name);

        if ($table === null) {
            return null;
        }

        return TenantArchiveIdentity::group(
            $this->archiveIdentity,
            TenantArchiveGroup::table($name),
            $table['transformer'],
            $table['transformer_version'],
        );
    }

    /**
     * Return one required table's deterministic group identity.
     */
    public function tableGroupIdentityOrFail(string $name): string
    {
        $identity = $this->tableGroupIdentity($name);

        if ($identity === null) {
            throw TenantImportException::invalidArchive(
                "table [{$name}] has no archive group identity",
            );
        }

        return $identity;
    }

    /**
     * Ensure one global reference uses the archive's exact declaration.
     *
     * @param list<array{name: string, kind: string, nullable: bool}> $foreignColumnDescriptors
     * @param list<array{name: string, kind: string, nullable: bool}> $compatibilityColumnDescriptors
     */
    public function ensureGlobalReferenceMatches(
        TenantGlobalReference $reference,
        array $foreignColumnDescriptors,
        array $compatibilityColumnDescriptors,
    ): void {
        $manifestReference = $this->globalReference($reference);

        if ($manifestReference === null) {
            throw TenantImportException::invalidArchive(
                "{$reference->label()} is absent from the manifest",
            );
        }

        if (
            $manifestReference['foreign_column_descriptors']
                !== $foreignColumnDescriptors
            || $manifestReference['compatibility_column_descriptors']
                !== $compatibilityColumnDescriptors
        ) {
            throw TenantImportException::invalidArchive(
                "{$reference->label()} has a different declaration or target schema. Align the configured reference and destination global table with the archive, or export a new archive.",
            );
        }
    }

    /**
     * Return one global reference's deterministic group identity.
     */
    private function globalReferenceGroupIdentity(
        TenantGlobalReference $reference,
    ): ?string {
        if ($this->globalReference($reference) === null) {
            return null;
        }

        return TenantArchiveIdentity::group(
            $this->archiveIdentity,
            TenantArchiveGroup::globalReference(
                $reference->table,
                $reference->columns,
                $reference->foreignTable,
                $reference->foreignColumns,
            ),
            null,
            null,
        );
    }

    /**
     * Return one required global reference's deterministic group identity.
     */
    public function globalReferenceGroupIdentityOrFail(
        TenantGlobalReference $reference,
    ): string {
        $identity = $this->globalReferenceGroupIdentity($reference);

        if ($identity === null) {
            throw TenantImportException::invalidArchive(
                "{$reference->label()} has no archive group identity",
            );
        }

        return $identity;
    }

    /**
     * Ensure one global morph uses the archive's exact declaration.
     *
     * @param array{name: string, kind: string, nullable: bool} $targetKeyDescriptor
     * @param list<array{name: string, kind: string, nullable: bool}> $compatibilityColumnDescriptors
     */
    public function ensureGlobalMorphMatches(
        TenantGlobalMorph $morph,
        array $targetKeyDescriptor,
        array $compatibilityColumnDescriptors,
    ): void {
        $manifestMorph = $this->globalMorph($morph);

        if ($manifestMorph === null) {
            throw TenantImportException::invalidArchive(
                "{$morph->label()} is absent from the manifest",
            );
        }

        if (
            $manifestMorph['target_table'] !== $morph->targetTable
            || $manifestMorph['target_key'] !== $morph->targetKey
            || $manifestMorph['target_key_descriptor']
                !== $targetKeyDescriptor
            || $manifestMorph['compatibility_column_descriptors']
                !== $compatibilityColumnDescriptors
        ) {
            throw TenantImportException::invalidArchive(
                "{$morph->label()} has a different declaration or target schema. Align the configured morph and destination global table with the archive, or export a new archive.",
            );
        }
    }

    /**
     * Return one global morph's deterministic group identity.
     */
    private function globalMorphGroupIdentity(
        TenantGlobalMorph $morph,
    ): ?string {
        if ($this->globalMorph($morph) === null) {
            return null;
        }

        return TenantArchiveIdentity::group(
            $this->archiveIdentity,
            TenantArchiveGroup::globalMorph(
                $morph->table,
                $morph->morph,
                $morph->alias,
            ),
            null,
            null,
        );
    }

    /**
     * Return one required global morph's deterministic group identity.
     */
    public function globalMorphGroupIdentityOrFail(
        TenantGlobalMorph $morph,
    ): string {
        $identity = $this->globalMorphGroupIdentity($morph);

        if ($identity === null) {
            throw TenantImportException::invalidArchive(
                "{$morph->label()} has no archive group identity",
            );
        }

        return $identity;
    }

    /**
     * Return every archive group expected by the manifest.
     *
     * @return array<string, array{identity: string, object_count: int}>
     */
    public function expectedGroups(): array
    {
        $groups = [];

        foreach ($this->tables as $table) {
            $group = TenantArchiveGroup::table($table['name']);
            $groups[$group] = [
                'identity' => TenantArchiveIdentity::group(
                    $this->archiveIdentity,
                    $group,
                    $table['transformer'],
                    $table['transformer_version'],
                ),
                'object_count' => $table['object_count'],
            ];
        }

        foreach ($this->globalReferences as $reference) {
            $group = TenantArchiveGroup::globalReference(
                $reference['table'],
                $reference['columns'],
                $reference['foreign_table'],
                $reference['foreign_columns'],
            );
            $groups[$group] = [
                'identity' => TenantArchiveIdentity::group(
                    $this->archiveIdentity,
                    $group,
                    null,
                    null,
                ),
                'object_count' => $reference['object_count'],
            ];
        }

        foreach ($this->globalMorphs as $morph) {
            $group = TenantArchiveGroup::globalMorph(
                $morph['table'],
                $morph['morph'],
                $morph['alias'],
            );
            $groups[$group] = [
                'identity' => TenantArchiveIdentity::group(
                    $this->archiveIdentity,
                    $group,
                    null,
                    null,
                ),
                'object_count' => $morph['object_count'],
            ];
        }

        foreach ($this->participants as $entry) {
            $group = TenantArchiveGroup::participant($entry['key']);
            $groups[$group] = [
                'identity' => TenantArchiveIdentity::group($this->archiveIdentity, $group, $entry['key'], (string) $entry['version']),
                'object_count' => $entry['object_count'],
            ];
        }

        ksort($groups);

        return $groups;
    }

    /**
     * Check dataset order and totals without multiplying untrusted sizes.
     *
     * @param array<mixed> $participants
     */
    private function validateParticipants(array $participants): void
    {
        if (! array_is_list($participants)) {
            throw TenantImportException::invalidArchive('participants must be a list');
        }

        $previous = null;
        foreach ($participants as $entry) {
            if (! is_array($entry) || count($entry) !== 6
                || ! is_string($key = $entry['key'] ?? null) || trim($key) === ''
                || ($previous !== null && strcmp($previous, $key) >= 0)
                || ! is_int($entry['version'] ?? null) || $entry['version'] < 1
                || ! TenantArchiveDatasetChunk::isMap($entry['metadata'] ?? null)) {
                throw TenantImportException::invalidArchive('expected unique datasets in key order with a positive version and valid metadata');
            }

            $count = $entry['object_count'] ?? null;
            $bytes = $entry['file_bytes'] ?? null;
            $largest = $entry['largest_file_bytes'] ?? null;
            if (! is_int($count) || $count < 0 || ! is_int($bytes) || $bytes < 0
                || ! is_int($largest) || $largest < 0 || $largest > $bytes
                || ($bytes > 0 && ($count === 0 || intdiv($bytes - 1, $count) >= $largest))) {
                throw TenantImportException::invalidArchive("dataset [{$key}] has inconsistent file totals");
            }
            $previous = $key;
        }
    }

    /**
     * Return one global-reference entry by declaration identity.
     *
     * @return null|array{
     *     table: string,
     *     columns: list<string>,
     *     foreign_table: string,
     *     foreign_columns: list<string>,
     *     foreign_column_descriptors: list<array{name: string, kind: string, nullable: bool}>,
     *     compatibility_column_descriptors: list<array{name: string, kind: string, nullable: bool}>,
     *     fact_count: int,
     *     object_count: int,
     *     largest_row_bytes: int
     * }
     */
    private function globalReference(
        TenantGlobalReference $reference,
    ): ?array {
        foreach ($this->globalReferences as $manifestReference) {
            if (
                $manifestReference['table'] === $reference->table
                && $manifestReference['columns'] === $reference->columns
                && $manifestReference['foreign_table']
                    === $reference->foreignTable
                && $manifestReference['foreign_columns']
                    === $reference->foreignColumns
            ) {
                return $manifestReference;
            }
        }

        return null;
    }

    /**
     * Return one required global-reference entry by declaration identity.
     *
     * @return array{
     *     table: string,
     *     columns: list<string>,
     *     foreign_table: string,
     *     foreign_columns: list<string>,
     *     foreign_column_descriptors: list<array{name: string, kind: string, nullable: bool}>,
     *     compatibility_column_descriptors: list<array{name: string, kind: string, nullable: bool}>,
     *     fact_count: int,
     *     object_count: int,
     *     largest_row_bytes: int
     * }
     */
    public function globalReferenceOrFail(
        TenantGlobalReference $reference,
    ): array {
        $entry = $this->globalReference($reference);

        if ($entry === null) {
            throw TenantImportException::invalidArchive(
                "{$reference->label()} is absent from manifest.json",
            );
        }

        return $entry;
    }

    /**
     * Return one global-morph entry by declaration identity.
     *
     * @return null|array{
     *     table: string,
     *     morph: string,
     *     alias: string,
     *     target_table: string,
     *     target_key: string,
     *     target_key_descriptor: array{name: string, kind: string, nullable: bool},
     *     compatibility_column_descriptors: list<array{name: string, kind: string, nullable: bool}>,
     *     fact_count: int,
     *     object_count: int,
     *     largest_row_bytes: int
     * }
     */
    private function globalMorph(TenantGlobalMorph $morph): ?array
    {
        foreach ($this->globalMorphs as $manifestMorph) {
            if (
                $manifestMorph['table'] === $morph->table
                && $manifestMorph['morph'] === $morph->morph
                && $manifestMorph['alias'] === $morph->alias
            ) {
                return $manifestMorph;
            }
        }

        return null;
    }

    /**
     * Return one required global-morph entry by declaration identity.
     *
     * @return array{
     *     table: string,
     *     morph: string,
     *     alias: string,
     *     target_table: string,
     *     target_key: string,
     *     target_key_descriptor: array{name: string, kind: string, nullable: bool},
     *     compatibility_column_descriptors: list<array{name: string, kind: string, nullable: bool}>,
     *     fact_count: int,
     *     object_count: int,
     *     largest_row_bytes: int
     * }
     */
    public function globalMorphOrFail(TenantGlobalMorph $morph): array
    {
        $entry = $this->globalMorph($morph);

        if ($entry === null) {
            throw TenantImportException::invalidArchive(
                "{$morph->label()} is absent from manifest.json",
            );
        }

        return $entry;
    }

    /**
     * Validate manifest table entries.
     *
     * @param list<array{
     *     name: string,
     *     portable_key: list<string>,
     *     transformer: null|string,
     *     transformer_version: null|string,
     *     row_count: int,
     *     object_count: int,
     *     largest_row_bytes: int,
     *     file_bytes: int,
     *     file_count: int
     * }> $tables
     */
    private function validateTables(array $tables): void
    {
        $names = [];

        foreach ($tables as $table) {
            $name = $table['name'] ?? null;
            $portableKey = $table['portable_key'] ?? null;
            $transformer = $table['transformer'] ?? null;
            $transformerVersion = $table['transformer_version'] ?? null;

            if (
                ! is_string($name)
                || $name === ''
                || isset($names[$name])
            ) {
                throw TenantImportException::invalidArchive(
                    'manifest tables must have unique non-empty names',
                );
            }

            $names[$name] = true;

            if (
                ! is_array($portableKey)
                || ! array_is_list($portableKey)
                || $portableKey === []
                || ! array_all(
                    $portableKey,
                    static fn (mixed $column): bool => is_string($column)
                        && $column !== '',
                )
                || count(array_unique($portableKey))
                    !== count($portableKey)
            ) {
                throw TenantImportException::invalidArchive(
                    "table [{$name}] has an invalid portable_key",
                );
            }

            if (
                ! array_key_exists('transformer', $table)
                || ! array_key_exists('transformer_version', $table)
                || ($transformer === null) !== ($transformerVersion === null)
                || ($transformer !== null && ! is_string($transformer))
                || ($transformerVersion !== null
                    && ! is_string($transformerVersion))
                || $transformer === ''
                || $transformerVersion === ''
            ) {
                throw TenantImportException::invalidArchive(
                    "table [{$name}] has an invalid projection descriptor",
                );
            }

            $this->validateSummary($table, "table [{$name}]", 'row_count');

            $bytes = $table['file_bytes'] ?? null;
            $files = $table['file_count'] ?? null;
            if (! is_int($files) || $files < 0 || ! is_int($bytes) || $bytes < 0
                || ($files === 0 && $bytes !== 0)
                || ($files > 0 && ($table['row_count'] === 0 || $transformer === null || $name === $this->rootTable))) {
                throw TenantImportException::invalidArchive("table [{$name}] has invalid file totals");
            }
        }

        if (! isset($names[$this->rootTable])) {
            throw TenantImportException::invalidArchive(
                "root table [{$this->rootTable}] is absent from the manifest",
            );
        }
    }

    /**
     * Validate global-reference ledger entries.
     *
     * @param list<array{
     *     table: string,
     *     columns: list<string>,
     *     foreign_table: string,
     *     foreign_columns: list<string>,
     *     foreign_column_descriptors: list<array{name: string, kind: string, nullable: bool}>,
     *     compatibility_column_descriptors: list<array{name: string, kind: string, nullable: bool}>,
     *     fact_count: int,
     *     object_count: int,
     *     largest_row_bytes: int
     * }> $references
     */
    private function validateGlobalReferences(array $references): void
    {
        $declarations = [];

        foreach ($references as $reference) {
            if (
                ! is_array($reference)
                || ! $this->validName($reference['table'] ?? null)
                || ! $this->validColumns($reference['columns'] ?? null)
                || ! $this->validName($reference['foreign_table'] ?? null)
                || ! $this->validColumns(
                    $reference['foreign_columns'] ?? null,
                )
            ) {
                throw TenantImportException::invalidArchive(
                    'manifest contains an invalid global-reference declaration identity',
                );
            }

            $label = TenantGlobalReference::describe(
                $reference['table'],
                $reference['columns'],
                $reference['foreign_table'],
                $reference['foreign_columns'],
            );

            if (
                count($reference['columns'])
                !== count($reference['foreign_columns'])
            ) {
                throw TenantImportException::invalidArchive(
                    "{$label} columns and foreign_columns must have the same number of entries",
                );
            }

            if (! $this->validDescriptors(
                $reference['foreign_column_descriptors'] ?? null,
                $reference['foreign_columns'],
            )) {
                throw TenantImportException::invalidArchive(
                    "{$label} has invalid foreign_column_descriptors",
                );
            }

            if (! $this->validCanonicalDescriptors(
                $reference['compatibility_column_descriptors'] ?? null,
            )) {
                throw TenantImportException::invalidArchive(
                    "{$label} has invalid compatibility_column_descriptors",
                );
            }

            $declaration = json_encode([
                $reference['table'],
                $reference['columns'],
                $reference['foreign_table'],
                $reference['foreign_columns'],
            ], JSON_THROW_ON_ERROR);

            if (isset($declarations[$declaration])) {
                throw TenantImportException::invalidArchive(
                    'manifest contains a duplicate global-reference declaration',
                );
            }

            $declarations[$declaration] = true;
            $this->validateSummary($reference, $label, 'fact_count');
        }
    }

    /**
     * Validate global-morph ledger entries.
     *
     * @param list<array{
     *     table: string,
     *     morph: string,
     *     alias: string,
     *     target_table: string,
     *     target_key: string,
     *     target_key_descriptor: array{name: string, kind: string, nullable: bool},
     *     compatibility_column_descriptors: list<array{name: string, kind: string, nullable: bool}>,
     *     fact_count: int,
     *     object_count: int,
     *     largest_row_bytes: int
     * }> $morphs
     */
    private function validateGlobalMorphs(array $morphs): void
    {
        $declarations = [];

        foreach ($morphs as $morph) {
            if (
                ! is_array($morph)
                || ! $this->validName($morph['table'] ?? null)
                || ! $this->validName($morph['morph'] ?? null)
                || ! $this->validName($morph['alias'] ?? null)
                || ! $this->validName($morph['target_table'] ?? null)
                || ! $this->validName($morph['target_key'] ?? null)
            ) {
                throw TenantImportException::invalidArchive(
                    'manifest contains an invalid global-morph declaration identity',
                );
            }

            $label = TenantGlobalMorph::describe(
                $morph['table'],
                $morph['morph'],
                $morph['alias'],
            );

            if (! $this->validDescriptor(
                $morph['target_key_descriptor'] ?? null,
                $morph['target_key'],
            )) {
                throw TenantImportException::invalidArchive(
                    "{$label} has an invalid target_key_descriptor",
                );
            }

            if (! $this->validCanonicalDescriptors(
                $morph['compatibility_column_descriptors'] ?? null,
            )) {
                throw TenantImportException::invalidArchive(
                    "{$label} has invalid compatibility_column_descriptors",
                );
            }

            $declaration = json_encode([
                $morph['table'],
                $morph['morph'],
                $morph['alias'],
            ], JSON_THROW_ON_ERROR);

            if (isset($declarations[$declaration])) {
                throw TenantImportException::invalidArchive(
                    'manifest contains a duplicate global-morph declaration',
                );
            }

            $declarations[$declaration] = true;
            $this->validateSummary($morph, $label, 'fact_count');
        }
    }

    /**
     * Validate a table or dependency group's summary.
     *
     * @param array<string, mixed> $group
     */
    private function validateSummary(
        array $group,
        string $description,
        string $countKey,
    ): void {
        $count = $group[$countKey] ?? null;
        $objectCount = $group['object_count'] ?? null;
        $largest = $group['largest_row_bytes'] ?? null;

        if (! is_int($count) || $count < 0) {
            throw TenantImportException::invalidArchive(
                "{$description} has an invalid {$countKey}",
            );
        }

        if (
            ! is_int($objectCount)
            || $objectCount < 0
            || ($count === 0) !== ($objectCount === 0)
            || $objectCount > $count
        ) {
            throw TenantImportException::invalidArchive(
                "{$description} has an invalid object_count",
            );
        }

        if (! is_int($largest) || $largest < 0 || ($count === 0 && $largest !== 0)) {
            throw TenantImportException::invalidArchive(
                "{$description} has an invalid largest_row_bytes",
            );
        }
    }

    /**
     * Determine whether a manifest name is valid.
     */
    private function validName(mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }

    /**
     * Determine whether a manifest column list is valid.
     */
    private function validColumns(mixed $columns): bool
    {
        return is_array($columns)
            && array_is_list($columns)
            && $columns !== []
            && array_all(
                $columns,
                fn (mixed $column): bool => $this->validName($column),
            )
            && count(array_unique($columns)) === count($columns);
    }

    /**
     * Determine whether portable descriptors match a column list.
     *
     * @param list<string> $columns
     */
    private function validDescriptors(
        mixed $descriptors,
        array $columns,
    ): bool {
        sort($columns);

        return $this->validCanonicalDescriptors($descriptors)
            && array_column($descriptors, 'name') === $columns;
    }

    /**
     * Determine whether portable descriptors use canonical column order.
     */
    private function validCanonicalDescriptors(mixed $descriptors): bool
    {
        if (! is_array($descriptors) || ! array_is_list($descriptors)) {
            return false;
        }

        $names = [];

        foreach ($descriptors as $descriptor) {
            $name = is_array($descriptor)
                ? ($descriptor['name'] ?? null)
                : null;

            if (
                ! $this->validName($name)
                || ! $this->validDescriptor($descriptor, $name)
            ) {
                return false;
            }

            $names[] = $name;
        }

        $canonical = array_values(array_unique($names));
        sort($canonical);

        return $names === $canonical;
    }

    /**
     * Determine whether one portable descriptor matches its column.
     */
    private function validDescriptor(
        mixed $descriptor,
        string $column,
    ): bool {
        return is_array($descriptor)
            && array_keys($descriptor) === ['name', 'kind', 'nullable']
            && $descriptor['name'] === $column
            && in_array($descriptor['kind'], [
                'binary',
                'boolean',
                'decimal',
                'float',
                'integer',
                'string',
            ], true)
            && is_bool($descriptor['nullable']);
    }

    /**
     * Return a required manifest string.
     *
     * @param array<string, mixed> $manifest
     */
    private static function string(
        array $manifest,
        string $field,
    ): string {
        $value = $manifest[$field] ?? null;

        if (! is_string($value) || $value === '') {
            throw TenantImportException::invalidArchive(
                "manifest field [{$field}] must be a non-empty string",
            );
        }

        return $value;
    }

    /**
     * Return a required manifest list.
     *
     * @param array<string, mixed> $manifest
     * @return list<mixed>
     */
    private static function list(array $manifest, string $field): array
    {
        $value = $manifest[$field] ?? null;

        if (! is_array($value) || ! array_is_list($value)) {
            throw TenantImportException::invalidArchive(
                "manifest field [{$field}] must be a list",
            );
        }

        return $value;
    }
}
