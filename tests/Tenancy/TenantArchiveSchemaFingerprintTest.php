<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Tenancy\Database\Archive\TenantArchiveRowCodec;
use Hypervel\Tenancy\Database\Archive\TenantArchiveSchemaFingerprint;
use Hypervel\Tenancy\Database\Archive\TenantRootTransformer;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tests\TestCase;

class TenantArchiveSchemaFingerprintTest extends TestCase
{
    /**
     * Assert physical and policy metadata do not affect portable schema identity.
     */
    public function testFingerprintsOnlyPortableExportedSchemaFacts(): void
    {
        $first = [
            $this->node(
                table: 'projects',
                driver: 'pgsql',
                columns: [
                    'tenant_id' => $this->column('tenant_id', 'uuid', 'uuid'),
                    'id' => $this->column('id', 'uuid', 'uuid'),
                ],
                foreignKeys: [$this->foreignKey(
                    ['tenant_id'],
                    'tenants',
                    ['id'],
                )],
            ),
            $this->node(
                table: 'tenants',
                driver: 'pgsql',
                transformer: TenantRootTransformer::class,
                transformerVersion: '2',
                columns: [
                    'id' => $this->column('id', 'uuid', 'uuid'),
                    'name' => $this->column('name', 'varchar', 'varchar'),
                ],
            ),
        ];
        $second = [
            $this->node(
                table: 'tenants',
                driver: 'sqlite',
                columns: [
                    'name' => $this->column('name', 'varchar', 'varchar'),
                    'id' => $this->column('id', 'varchar', 'varchar'),
                ],
                portableKey: ['id'],
                transformer: TenantRootTransformer::class,
                transformerVersion: '2',
                rlsExempt: true,
            ),
            $this->node(
                table: 'projects',
                driver: 'sqlite',
                columns: [
                    'id' => $this->column('id', 'varchar', 'varchar'),
                    'tenant_id' => $this->column(
                        'tenant_id',
                        'varchar',
                        'varchar',
                    ),
                ],
                foreignKeys: [$this->foreignKey(
                    ['tenant_id'],
                    'tenants',
                    ['id'],
                )],
            ),
        ];
        $fingerprint = new TenantArchiveSchemaFingerprint(
            new TenantArchiveRowCodec,
        );

        $firstFingerprint = $fingerprint->fingerprint($first);

        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $firstFingerprint);
        $this->assertSame($firstFingerprint, $fingerprint->fingerprint($second));
    }

    /**
     * Assert portable column shape changes alter the fingerprint.
     */
    public function testColumnShapeChangesFingerprint(): void
    {
        $fingerprint = new TenantArchiveSchemaFingerprint(
            new TenantArchiveRowCodec,
        );
        $required = $this->node(
            table: 'tenants',
            columns: [
                'id' => $this->column('id', 'uuid', 'uuid'),
            ],
        );
        $nullable = $this->node(
            table: 'tenants',
            columns: [
                'id' => $this->column(
                    'id',
                    'uuid',
                    'uuid',
                    nullable: true,
                ),
            ],
        );

        $this->assertNotSame(
            $fingerprint->fingerprint([$required]),
            $fingerprint->fingerprint([$nullable]),
        );
    }

    /**
     * Assert exported foreign-key topology changes alter the fingerprint.
     */
    public function testExportedForeignKeyTopologyChangesFingerprint(): void
    {
        $fingerprint = new TenantArchiveSchemaFingerprint(
            new TenantArchiveRowCodec,
        );
        $parent = $this->node(
            table: 'tenants',
            columns: [
                'id' => $this->column('id', 'uuid', 'uuid'),
            ],
        );
        $child = $this->node(
            table: 'projects',
            columns: [
                'tenant_id' => $this->column('tenant_id', 'uuid', 'uuid'),
            ],
        );
        $referencingChild = $this->node(
            table: 'projects',
            columns: $child->columns,
            foreignKeys: [$this->foreignKey(
                ['tenant_id'],
                'tenants',
                ['id'],
            )],
        );

        $this->assertNotSame(
            $fingerprint->fingerprint([$parent, $child]),
            $fingerprint->fingerprint([$parent, $referencingChild]),
        );
    }

    /**
     * Assert excluded tables and references into them are absent.
     */
    public function testExportExcludedFactsDoNotAffectFingerprint(): void
    {
        $fingerprint = new TenantArchiveSchemaFingerprint(
            new TenantArchiveRowCodec,
        );
        $root = $this->node(
            table: 'tenants',
            columns: [
                'id' => $this->column('id', 'uuid', 'uuid'),
            ],
        );
        $credential = $this->node(
            table: 'personal_access_tokens',
            columns: [
                'tenant_id' => $this->column('tenant_id', 'uuid', 'uuid'),
                'secret' => $this->column('secret', 'text', 'text'),
            ],
            foreignKeys: [$this->foreignKey(
                ['tenant_id'],
                'tenants',
                ['id'],
            )],
            exportExcluded: true,
        );

        $this->assertSame(
            $fingerprint->fingerprint([$root]),
            $fingerprint->fingerprint([$root, $credential]),
        );
    }

    /**
     * Create a tenant-owned table node.
     *
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool}> $columns
     * @param list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>}> $foreignKeys
     * @param list<list<string>> $deferredReferences
     */
    private function node(
        string $table,
        array $columns,
        string $driver = 'pgsql',
        array $foreignKeys = [],
        ?array $portableKey = null,
        ?string $transformer = null,
        ?string $transformerVersion = null,
        bool $rlsExempt = false,
        bool $exportExcluded = false,
        array $deferredReferences = [],
    ): TenantTableNode {
        return new TenantTableNode(
            driver: $driver,
            table: $table,
            columns: $columns,
            rlsExempt: $rlsExempt,
            exportExcluded: $exportExcluded,
            portableKey: $portableKey,
            transformer: $transformer,
            transformerVersion: $transformerVersion,
            purge: PurgeStrategy::Raw,
            purgeModel: null,
            foreignKeys: $foreignKeys,
            deferredReferences: $deferredReferences,
            globalReferences: [],
            globalMorphs: [],
        );
    }

    /**
     * Return canonical column metadata.
     *
     * @return array{name: string, type: string, type_name: string, nullable: bool}
     */
    private function column(
        string $name,
        string $type,
        string $typeName,
        bool $nullable = false,
    ): array {
        return [
            'name' => $name,
            'type' => $type,
            'type_name' => $typeName,
            'nullable' => $nullable,
        ];
    }

    /**
     * Return one foreign-key fact.
     *
     * @param list<string> $columns
     * @param list<string> $foreignColumns
     * @return array{columns: list<string>, foreign_table: string, foreign_columns: list<string>}
     */
    private function foreignKey(
        array $columns,
        string $foreignTable,
        array $foreignColumns,
    ): array {
        return [
            'columns' => $columns,
            'foreign_table' => $foreignTable,
            'foreign_columns' => $foreignColumns,
        ];
    }
}
