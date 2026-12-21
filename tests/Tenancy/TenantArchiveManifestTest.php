<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Archive\TenantArchiveGroup;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantRootTransformer;
use Hypervel\Tenancy\Database\Graph\TenantGlobalMorph;
use Hypervel\Tenancy\Database\Graph\TenantGlobalReference;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function hash;
use function json_decode;
use function json_encode;
use function str_repeat;
use function str_replace;

class TenantArchiveManifestTest extends TestCase
{
    /**
     * Assert manifests round-trip without changing their canonical JSON.
     */
    public function testRoundTripsCanonicalManifest(): void
    {
        $manifest = new TenantArchiveManifest(
            operationUuid: (string) Str::uuid7(),
            tenantKey: (string) Str::uuid7(),
            exportedAt: '2026-07-26T12:00:00.000000Z',
            schemaFingerprint: str_repeat('a', 32),
            sourceDriver: 'sqlite',
            rootTable: 'tenants',
            tables: [[
                'name' => 'tenants',
                'portable_key' => ['id'],
                'transformer' => TenantRootTransformer::class,
                'transformer_version' => '4',
                'row_count' => 1,
                'object_count' => 1,
                'largest_row_bytes' => 36,
                'file_bytes' => 0,
                'file_count' => 0,
            ]],
            globalReferences: [$this->reference()],
            globalMorphs: [$this->morph()],
        );

        $decoded = TenantArchiveManifest::fromJson(
            $manifest->toJson(),
        );

        $this->assertSame($manifest->toJson(), $decoded->toJson());
        $this->assertSame(
            hash('xxh128', $manifest->toJson()),
            $manifest->hash(),
        );
        $this->assertSame($manifest->hash(), $decoded->hash());
        $this->assertStringNotContainsString(
            '"compatibility_columns"',
            $decoded->toJson(),
        );
        $this->assertSame('sqlite', $decoded->sourceDriver);
        $this->assertSame(
            $manifest->archiveIdentity,
            $decoded->archiveIdentity,
        );
        $this->assertSame(
            $manifest->tableGroupIdentityOrFail('tenants'),
            $decoded->tableGroupIdentityOrFail('tenants'),
        );
        $this->assertSame(
            $manifest->tables[0],
            $decoded->tableOrFail('tenants'),
        );
        $this->assertSame(
            $manifest->globalReferences,
            $decoded->globalReferences,
        );
        $this->assertSame(
            $manifest->globalMorphs,
            $decoded->globalMorphs,
        );
        $decoded->ensureTableProjectionMatches(
            'tenants',
            TenantRootTransformer::class,
            '4',
        );
        $decoded->ensureTablePortableKeyMatches('tenants', ['id']);

        $reference = $this->globalReference();
        $morph = $this->globalMorph();
        $this->assertSame(
            $manifest->globalReferences[0],
            $decoded->globalReferenceOrFail($reference),
        );
        $this->assertSame(
            $manifest->globalMorphs[0],
            $decoded->globalMorphOrFail($morph),
        );
        $decoded->ensureGlobalReferenceMatches(
            $reference,
            [$this->descriptor('id', 'string')],
            [$this->descriptor('code', 'string')],
        );
        $decoded->ensureGlobalMorphMatches(
            $morph,
            $this->descriptor('id', 'string'),
            [$this->descriptor('email', 'string')],
        );
        $this->assertSame(
            $manifest->globalReferenceGroupIdentityOrFail($reference),
            $decoded->globalReferenceGroupIdentityOrFail($reference),
        );
        $this->assertSame(
            $manifest->globalMorphGroupIdentityOrFail($morph),
            $decoded->globalMorphGroupIdentityOrFail($morph),
        );
        $this->assertSame(
            $manifest->tableGroupIdentityOrFail('tenants'),
            $decoded->tableGroupIdentityOrFail('tenants'),
        );
        $this->assertSame([
            TenantArchiveGroup::globalMorph(
                'tenant_access_grants',
                'subject',
                'user',
            ) => [
                'identity' => $decoded->globalMorphGroupIdentityOrFail(
                    $morph,
                ),
                'object_count' => 1,
            ],
            TenantArchiveGroup::globalReference(
                'orders',
                ['currency_id'],
                'currencies',
                ['id'],
            ) => [
                'identity' => $decoded->globalReferenceGroupIdentityOrFail(
                    $reference,
                ),
                'object_count' => 1,
            ],
            TenantArchiveGroup::table('tenants') => [
                'identity' => $decoded->tableGroupIdentityOrFail('tenants'),
                'object_count' => 1,
            ],
        ], $decoded->expectedGroups());
    }

    #[TestWith([['object_count' => 0]])]
    #[TestWith([['largest_file_bytes' => 2]])]
    #[TestWith([['largest_file_bytes' => 6]])]
    #[TestWith([['metadata' => ['invalid list']]])]
    #[TestWith([['version' => 0]])]
    #[TestWith([['key' => '']])]
    public function testRejectsInvalidParticipantSummaries(array $changes): void
    {
        $manifest = json_decode($this->manifest()->toJson(), true, flags: JSON_THROW_ON_ERROR);
        $manifest['participants'] = [$changes + [
            'key' => 'audit', 'version' => 1, 'metadata' => [],
            'object_count' => 2, 'file_bytes' => 5, 'largest_file_bytes' => 3,
        ]];

        $this->expectException(TenantImportException::class);
        TenantArchiveManifest::fromJson(json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    public function testRejectsAnUnclaimedFileOnTheRootEvenWhenEmpty(): void
    {
        $manifest = json_decode($this->manifest()->toJson(), true, flags: JSON_THROW_ON_ERROR);
        $manifest['tables'][0]['file_count'] = 1;

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('invalid file totals');
        TenantArchiveManifest::fromJson(json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    public function testRejectsANonzeroLargestRowForAnEmptyGroup(): void
    {
        $manifest = json_decode($this->manifest()->toJson(), true, flags: JSON_THROW_ON_ERROR);
        $manifest['tables'][0]['object_count'] = $manifest['tables'][0]['row_count'] = 0;

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('invalid largest_row_bytes');
        TenantArchiveManifest::fromJson(json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    /**
     * Assert a required table lookup reports a missing manifest entry.
     */
    public function testRequiredTableLookupRejectsMissingEntry(): void
    {
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'table [deploys] is absent from manifest.json',
        );

        $this->manifest()->tableOrFail('deploys');
    }

    /**
     * Assert non-empty tables must contain one or more objects.
     */
    public function testRejectsIncoherentObjectCount(): void
    {
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'invalid object_count',
        );

        new TenantArchiveManifest(
            operationUuid: (string) Str::uuid7(),
            tenantKey: (string) Str::uuid7(),
            exportedAt: '2026-07-26T12:00:00.000000Z',
            schemaFingerprint: str_repeat('a', 32),
            sourceDriver: 'sqlite',
            rootTable: 'tenants',
            tables: [[
                'name' => 'tenants',
                'portable_key' => ['id'],
                'transformer' => TenantRootTransformer::class,
                'transformer_version' => '4',
                'row_count' => 1,
                'object_count' => 0,
                'largest_row_bytes' => 36,
                'file_bytes' => 0,
                'file_count' => 0,
            ]],
        );
    }

    /**
     * Assert archive objects cannot outnumber the rows they contain.
     */
    public function testRejectsObjectCountGreaterThanRowCount(): void
    {
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'table [tenants] has an invalid object_count',
        );

        new TenantArchiveManifest(
            operationUuid: (string) Str::uuid7(),
            tenantKey: (string) Str::uuid7(),
            exportedAt: '2026-07-26T12:00:00.000000Z',
            schemaFingerprint: str_repeat('a', 32),
            sourceDriver: 'sqlite',
            rootTable: 'tenants',
            tables: [[
                'name' => 'tenants',
                'portable_key' => ['id'],
                'transformer' => TenantRootTransformer::class,
                'transformer_version' => '4',
                'row_count' => 1,
                'object_count' => 2,
                'largest_row_bytes' => 36,
                'file_bytes' => 0,
                'file_count' => 0,
            ]],
        );
    }

    /**
     * Assert non-empty dependency ledgers contain one or more objects.
     */
    public function testRejectsIncoherentLedgerObjectCount(): void
    {
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'global reference [orders(currency_id)->currencies(id)] has an invalid object_count',
        );

        new TenantArchiveManifest(
            operationUuid: (string) Str::uuid7(),
            tenantKey: (string) Str::uuid7(),
            exportedAt: '2026-07-26T12:00:00.000000Z',
            schemaFingerprint: str_repeat('a', 32),
            sourceDriver: 'sqlite',
            rootTable: 'tenants',
            tables: [[
                'name' => 'tenants',
                'portable_key' => ['id'],
                'transformer' => TenantRootTransformer::class,
                'transformer_version' => '4',
                'row_count' => 1,
                'object_count' => 1,
                'largest_row_bytes' => 36,
                'file_bytes' => 0,
                'file_count' => 0,
            ]],
            globalReferences: [[
                'table' => 'orders',
                'columns' => ['currency_id'],
                'foreign_table' => 'currencies',
                'foreign_columns' => ['id'],
                'foreign_column_descriptors' => [
                    $this->descriptor('id', 'string'),
                ],
                'compatibility_column_descriptors' => [
                    $this->descriptor('code', 'string'),
                ],
                'fact_count' => 1,
                'object_count' => 0,
                'largest_row_bytes' => 36,
            ]],
        );
    }

    /**
     * Assert dependency objects cannot outnumber the facts they contain.
     */
    public function testRejectsLedgerObjectCountGreaterThanFactCount(): void
    {
        $reference = $this->reference();
        $reference['object_count'] = 2;

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'global reference [orders(currency_id)->currencies(id)] has an invalid object_count',
        );

        new TenantArchiveManifest(
            operationUuid: (string) Str::uuid7(),
            tenantKey: (string) Str::uuid7(),
            exportedAt: '2026-07-26T12:00:00.000000Z',
            schemaFingerprint: str_repeat('a', 32),
            sourceDriver: 'sqlite',
            rootTable: 'tenants',
            tables: $this->manifest()->tables,
            globalReferences: [$reference],
        );
    }

    /**
     * Assert duplicate dependency declarations are rejected.
     */
    public function testRejectsDuplicateDependencyDeclarations(): void
    {
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'duplicate global-reference declaration',
        );

        new TenantArchiveManifest(
            operationUuid: (string) Str::uuid7(),
            tenantKey: (string) Str::uuid7(),
            exportedAt: '2026-07-26T12:00:00.000000Z',
            schemaFingerprint: str_repeat('a', 32),
            sourceDriver: 'sqlite',
            rootTable: 'tenants',
            tables: [[
                'name' => 'tenants',
                'portable_key' => ['id'],
                'transformer' => TenantRootTransformer::class,
                'transformer_version' => '4',
                'row_count' => 1,
                'object_count' => 1,
                'largest_row_bytes' => 36,
                'file_bytes' => 0,
                'file_count' => 0,
            ]],
            globalReferences: [
                $this->reference(),
                $this->reference(),
            ],
        );
    }

    /**
     * Assert archive identity cannot disagree with its source facts.
     */
    public function testRejectsSubstitutedArchiveIdentity(): void
    {
        $manifest = $this->manifest();
        $substituted = str_replace(
            $manifest->archiveIdentity,
            str_repeat('f', 32),
            $manifest->toJson(),
        );

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('invalid archive_identity');

        TenantArchiveManifest::fromJson($substituted);
    }

    /**
     * Assert manifests reject schema checksums outside the exact wire format.
     */
    public function testRejectsSchemaChecksumWithTrailingNewline(): void
    {
        $facts = json_decode(
            $this->manifest()->toJson(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $facts['schema_fingerprint'] .= "\n";

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'schema_fingerprint must be a lowercase xxh128 checksum',
        );

        TenantArchiveManifest::fromJson(
            json_encode($facts, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Assert manifests reject non-canonical tenant keys during decoding.
     */
    #[DataProvider('nonCanonicalTenantKeys')]
    public function testRejectsNonCanonicalTenantKey(string $tenantKey): void
    {
        $facts = json_decode(
            $this->manifest()->toJson(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $facts['tenant_key'] = $tenantKey;

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'tenant_key must be the canonical landlord key or a lowercase UUIDv7',
        );

        TenantArchiveManifest::fromJson(
            json_encode($facts, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Provide tenant keys outside the archive contract.
     *
     * @return array<string, array{string}>
     */
    public static function nonCanonicalTenantKeys(): array
    {
        return [
            'uppercase UUIDv7' => [
                '019BF898-DADC-7D18-A295-FDDDBCB1E6A6',
            ],
            'lowercase UUIDv4' => [
                '76d3407e-e090-48c3-a6e7-3ab814e09535',
            ],
        ];
    }

    #[TestWith([TenantRootTransformer::class, '3'], 'different version')]
    #[TestWith(['another-projection', '4'], 'different name at the same version')]
    public function testRejectsProjectionMismatch(string $name, string $version): void
    {
        $manifest = $this->manifest();

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'table [tenants] has a different archive projection. Match the archive name and transformer version',
        );

        $manifest->ensureTableProjectionMatches(
            'tenants',
            $name,
            $version,
        );
    }

    /**
     * Assert completed archives require the exact portable key.
     */
    public function testRejectsPortableKeyMismatch(): void
    {
        $manifest = $this->manifest();

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'Align its table policy with the archive',
        );

        $manifest->ensureTablePortableKeyMatches('tenants', ['tenant_id', 'id']);
    }

    /**
     * Assert dependency declarations require exact target descriptors.
     */
    public function testRejectsDependencyDescriptorMismatch(): void
    {
        $manifest = new TenantArchiveManifest(
            operationUuid: (string) Str::uuid7(),
            tenantKey: (string) Str::uuid7(),
            exportedAt: '2026-07-26T12:00:00.000000Z',
            schemaFingerprint: str_repeat('a', 32),
            sourceDriver: 'sqlite',
            rootTable: 'tenants',
            tables: $this->manifest()->tables,
            globalReferences: [$this->reference()],
        );

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'different declaration or target schema',
        );

        $manifest->ensureGlobalReferenceMatches(
            $this->globalReference(),
            [$this->descriptor('id', 'integer')],
            [$this->descriptor('code', 'string')],
        );
    }

    /**
     * Assert global morphs require the exact target declaration.
     */
    public function testRejectsGlobalMorphDeclarationMismatch(): void
    {
        $manifest = new TenantArchiveManifest(
            operationUuid: (string) Str::uuid7(),
            tenantKey: (string) Str::uuid7(),
            exportedAt: '2026-07-26T12:00:00.000000Z',
            schemaFingerprint: str_repeat('a', 32),
            sourceDriver: 'sqlite',
            rootTable: 'tenants',
            tables: $this->manifest()->tables,
            globalMorphs: [$this->morph()],
        );

        $morph = $this->globalMorph();
        $morph = new TenantGlobalMorph(
            table: $morph->table,
            morph: $morph->morph,
            alias: $morph->alias,
            targetTable: 'archived_users',
            targetKey: $morph->targetKey,
            compatibilityColumns: $morph->compatibilityColumns,
            targetKeyMetadata: $morph->targetKeyMetadata,
            targetCompatibilityColumns: $morph->targetCompatibilityColumns,
        );

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'different declaration or target schema',
        );

        $manifest->ensureGlobalMorphMatches(
            $morph,
            $this->descriptor('id', 'string'),
            [$this->descriptor('email', 'string')],
        );
    }

    /**
     * Assert dependency descriptors match their declared columns.
     */
    public function testRejectsMalformedDependencyDescriptors(): void
    {
        $reference = $this->reference();
        $reference['foreign_column_descriptors'] = [
            $this->descriptor('other_id', 'string'),
        ];

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'global reference [orders(currency_id)->currencies(id)] has invalid foreign_column_descriptors',
        );

        new TenantArchiveManifest(
            operationUuid: (string) Str::uuid7(),
            tenantKey: (string) Str::uuid7(),
            exportedAt: '2026-07-26T12:00:00.000000Z',
            schemaFingerprint: str_repeat('a', 32),
            sourceDriver: 'sqlite',
            rootTable: 'tenants',
            tables: $this->manifest()->tables,
            globalReferences: [$reference],
        );
    }

    /**
     * Assert dependency descriptors use canonical column-name order.
     */
    public function testRejectsNonCanonicalDependencyDescriptors(): void
    {
        $reference = $this->reference();
        $reference['compatibility_column_descriptors'] = [
            $this->descriptor('symbol', 'string'),
            $this->descriptor('code', 'string'),
        ];

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'global reference [orders(currency_id)->currencies(id)] has invalid compatibility_column_descriptors',
        );

        new TenantArchiveManifest(
            operationUuid: (string) Str::uuid7(),
            tenantKey: (string) Str::uuid7(),
            exportedAt: '2026-07-26T12:00:00.000000Z',
            schemaFingerprint: str_repeat('a', 32),
            sourceDriver: 'sqlite',
            rootTable: 'tenants',
            tables: $this->manifest()->tables,
            globalReferences: [$reference],
        );
    }

    /**
     * Assert every manifest table carries a complete projection descriptor.
     */
    public function testRejectsPartialProjectionDescriptor(): void
    {
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('invalid projection descriptor');

        new TenantArchiveManifest(
            operationUuid: (string) Str::uuid7(),
            tenantKey: (string) Str::uuid7(),
            exportedAt: '2026-07-26T12:00:00.000000Z',
            schemaFingerprint: str_repeat('a', 32),
            sourceDriver: 'sqlite',
            rootTable: 'tenants',
            tables: [[
                'name' => 'tenants',
                'portable_key' => ['id'],
                'transformer' => TenantRootTransformer::class,
                'transformer_version' => null,
                'row_count' => 1,
                'object_count' => 1,
                'largest_row_bytes' => 36,
                'file_bytes' => 0,
                'file_count' => 0,
            ]],
        );
    }

    /**
     * Return a valid archive manifest.
     */
    protected function manifest(): TenantArchiveManifest
    {
        return new TenantArchiveManifest(
            operationUuid: (string) Str::uuid7(),
            tenantKey: (string) Str::uuid7(),
            exportedAt: '2026-07-26T12:00:00.000000Z',
            schemaFingerprint: str_repeat('a', 32),
            sourceDriver: 'sqlite',
            rootTable: 'tenants',
            tables: [[
                'name' => 'tenants',
                'portable_key' => ['id'],
                'transformer' => TenantRootTransformer::class,
                'transformer_version' => '4',
                'row_count' => 1,
                'object_count' => 1,
                'largest_row_bytes' => 36,
                'file_bytes' => 0,
                'file_count' => 0,
            ]],
        );
    }

    /**
     * Return a valid global-reference ledger entry.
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
    protected function reference(): array
    {
        return [
            'table' => 'orders',
            'columns' => ['currency_id'],
            'foreign_table' => 'currencies',
            'foreign_columns' => ['id'],
            'foreign_column_descriptors' => [
                $this->descriptor('id', 'string'),
            ],
            'compatibility_column_descriptors' => [
                $this->descriptor('code', 'string'),
            ],
            'fact_count' => 1,
            'object_count' => 1,
            'largest_row_bytes' => 36,
        ];
    }

    /**
     * Return a valid global-morph ledger entry.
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
    protected function morph(): array
    {
        return [
            'table' => 'tenant_access_grants',
            'morph' => 'subject',
            'alias' => 'user',
            'target_table' => 'users',
            'target_key' => 'id',
            'target_key_descriptor' => $this->descriptor('id', 'string'),
            'compatibility_column_descriptors' => [
                $this->descriptor('email', 'string'),
            ],
            'fact_count' => 1,
            'object_count' => 1,
            'largest_row_bytes' => 36,
        ];
    }

    /**
     * Return the global-reference graph fact matching the fixture.
     */
    protected function globalReference(): TenantGlobalReference
    {
        return new TenantGlobalReference(
            table: 'orders',
            columns: ['currency_id'],
            foreignTable: 'currencies',
            foreignColumns: ['id'],
            compatibilityColumns: ['code'],
            targetIdentityColumns: [],
            targetCompatibilityColumns: [],
        );
    }

    /**
     * Return the global-morph graph fact matching the fixture.
     */
    protected function globalMorph(): TenantGlobalMorph
    {
        return new TenantGlobalMorph(
            table: 'tenant_access_grants',
            morph: 'subject',
            alias: 'user',
            targetTable: 'users',
            targetKey: 'id',
            compatibilityColumns: ['email'],
            targetKeyMetadata: [
                'name' => 'id',
                'type' => 'varchar',
                'type_name' => 'varchar',
                'nullable' => false,
            ],
            targetCompatibilityColumns: [],
        );
    }

    /**
     * Build one portable column descriptor.
     *
     * @return array{name: string, kind: string, nullable: bool}
     */
    protected function descriptor(
        string $name,
        string $kind,
        bool $nullable = false,
    ): array {
        return [
            'name' => $name,
            'kind' => $kind,
            'nullable' => $nullable,
        ];
    }
}
