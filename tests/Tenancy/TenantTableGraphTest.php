<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\TenantTableGraphTest;

use Closure;
use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Contracts\TenantTableTransformer;
use Hypervel\Tenancy\Database\Archive\TenantArchiveSchemaFingerprint;
use Hypervel\Tenancy\Database\Archive\TenantDomainTransformer;
use Hypervel\Tenancy\Database\Archive\TenantRootTransformer;
use Hypervel\Tenancy\Database\Graph\FrameworkGlobalTables;
use Hypervel\Tenancy\Database\Graph\TenantGlobalMorph;
use Hypervel\Tenancy\Database\Graph\TenantGlobalReference;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\UnclassifiedTablesException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use stdClass;
use UnitEnum;

use function array_column;
use function array_filter;
use function array_keys;
use function array_reverse;
use function array_search;
use function count;
use function ksort;
use function sort;
use function str_starts_with;

#[WithConfig('database.default', 'testing')]
class TenantTableGraphTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Assert owned tables are returned parent-first without duplicate edges.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testOwnedTablesAreOrderedParentFirst(): void
    {
        $this->createOwnedTable('graph_accounts', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id']);
        });
        $this->createOwnedTable('graph_transfers', function (Blueprint $table): void {
            $table->uuid('from_account_id');
            $table->uuid('to_account_id');
            $table->sameTenantForeign(
                'graph_accounts',
                'from_account_id',
            );
            $table->sameTenantForeign(
                'graph_accounts',
                'to_account_id',
            );
        });

        $tables = array_column($this->graph()->tables(), 'table');

        $this->assertLessThan(
            array_search('graph_accounts', $tables, true),
            array_search('tenants', $tables, true),
        );
        $this->assertLessThan(
            array_search('graph_transfers', $tables, true),
            array_search('graph_accounts', $tables, true),
        );
    }

    /**
     * Assert graph nodes retain canonical archive column metadata.
     */
    public function testNodesRetainCanonicalColumnMetadata(): void
    {
        $this->createOwnedTable('graph_column_metadata', function (Blueprint $table): void {
            $table->string('zeta')->nullable();
            $table->boolean('alpha');
        });

        $node = $this->node('graph_column_metadata');
        $columns = $node->columns;
        $names = array_keys($columns);
        $sortedNames = $names;
        sort($sortedNames);

        $this->assertSame('sqlite', $node->driver);
        $this->assertSame($sortedNames, $names);

        foreach ($columns as $name => $column) {
            $this->assertSame(
                ['name', 'type', 'type_name', 'nullable'],
                array_keys($column),
            );
            $this->assertSame($name, $column['name']);
        }

        $this->assertTrue($columns['zeta']['nullable']);
        $this->assertFalse($columns['alpha']['nullable']);
    }

    /**
     * Assert core table policies and global tables are registered by their owning module.
     */
    public function testCoreTablePoliciesAreRegistered(): void
    {
        $root = $this->archiveNode('tenants');
        $domains = $this->archiveNode('tenant_domains');
        $handoffs = $this->node('session_handoff_tokens');
        $impersonation = $this->node('impersonation_tokens');

        $this->assertTrue($root->rlsExempt);
        $this->assertSame(TenantRootTransformer::class, $root->transformer);
        $this->assertSame('3', $root->transformerVersion);
        $this->assertTrue($domains->rlsExempt);
        $this->assertSame(PurgeStrategy::ViaModel, $domains->purge);
        $this->assertSame(TenantDomain::class, $domains->purgeModel);
        $this->assertSame(
            TenantDomainTransformer::class,
            $domains->transformer,
        );
        $this->assertSame('2', $domains->transformerVersion);
        $this->assertTrue($handoffs->exportExcluded);
        $this->assertTrue($impersonation->exportExcluded);
        $this->assertNotContains(
            'tenant_purge_records',
            config('tenancy.schema.global_tables'),
        );
        $this->assertNotContains(
            'tenant_purge_records',
            $this->graph()->unclassifiedTables(),
        );
    }

    /**
     * Assert unclassified tables are reported and block graph consumers.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testUnclassifiedTablesFailClosed(): void
    {
        $this->createTable('graph_unclassified', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });

        $this->assertContains(
            'graph_unclassified',
            $this->graph()->unclassifiedTables(),
        );

        $this->expectException(UnclassifiedTablesException::class);
        $this->expectExceptionMessage('graph_unclassified');

        $this->graph()->tables();
    }

    /**
     * Assert the framework rate limit table is classified as global.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testRateLimitTableIsClassifiedAsGlobal(): void
    {
        $this->createTable('rate_limits', function (Blueprint $table): void {
            $table->char('key', 32)->primary();
            $table->unsignedBigInteger('value')->default(0);
            $table->unsignedBigInteger('secondary_value')->default(0);
            $table->unsignedBigInteger('expires_at')->index();
        });

        $this->assertNotContains(
            'rate_limits',
            $this->graph()->unclassifiedTables(),
        );
    }

    /**
     * Assert a nullable ownership column is rejected.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testTenantOwnershipMustBeNonNull(): void
    {
        $this->createTable('graph_nullable_ownership', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable();
            $table->foreign('tenant_id')->references('id')->on('tenants');
        });

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            '[graph_nullable_ownership.tenant_id] must be non-null',
        );

        $this->graph()->tables();
    }

    /**
     * Assert an ownership column must be tied to the configured tenant root.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testTenantOwnershipRequiresAnAnchor(): void
    {
        $this->createTable('graph_unbound_ownership', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->index();
        });

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            '[graph_unbound_ownership] is not tied to [tenants.id]',
        );

        $this->graph()->tables();
    }

    /**
     * Assert non-null same-tenant keys anchor tables through anchored parents.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testSameTenantKeysAnchorTablesTransitively(): void
    {
        $this->createOwnedTable('graph_anchor_parents', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id']);
        });
        $this->createTable('graph_anchor_children', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->foreignUuid('parent_id');
            $table->sameTenantForeign('graph_anchor_parents', 'parent_id');
            $table->unique(['tenant_id', 'id']);
        });
        $this->createTable('graph_anchor_grandchildren', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->foreignUuid('child_id');
            $table->sameTenantForeign('graph_anchor_children', 'child_id')
                ->cascadeOnDelete();
            $table->index(['tenant_id', 'child_id']);
        });

        $tables = array_column($this->graph()->tables(), 'table');

        $this->assertContains('graph_anchor_children', $tables);
        $this->assertContains('graph_anchor_grandchildren', $tables);
    }

    /**
     * Assert keys that can be detached or redirected do not anchor a table.
     */
    #[DataProvider('detachableKeys')]
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testDetachableSameTenantKeysDoNotAnchor(Closure $key): void
    {
        $this->createOwnedTable('graph_anchor_parents', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id']);
        });
        $this->createTable('graph_detached_children', function (Blueprint $table) use ($key): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->index();
            $key($table);
        });

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            '[graph_detached_children] is not tied to [tenants.id]',
        );

        $this->graph()->tables();
    }

    /**
     * Provide same-tenant keys that cannot anchor their table.
     *
     * @return iterable<string, array{Closure(Blueprint): void}>
     */
    public static function detachableKeys(): iterable
    {
        yield 'nullable key' => [static function (Blueprint $table): void {
            $table->uuid('parent_id')->nullable();
            $table->sameTenantForeign('graph_anchor_parents', 'parent_id');
        }];
        yield 'set null on delete' => [static function (Blueprint $table): void {
            $table->foreignUuid('parent_id')->nullable();
            $table->sameTenantForeign('graph_anchor_parents', 'parent_id')
                ->nullOnDelete();
        }];
        yield 'set default on delete' => [static function (Blueprint $table): void {
            $table->foreignUuid('parent_id');
            $table->sameTenantForeign('graph_anchor_parents', 'parent_id')
                ->onDelete('set default');
        }];
        yield 'set null on update' => [static function (Blueprint $table): void {
            $table->foreignUuid('parent_id')->nullable();
            $table->sameTenantForeign('graph_anchor_parents', 'parent_id')
                ->nullOnUpdate();
        }];
    }

    /**
     * Assert tables that only reference each other never anchor themselves.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testCycleWithoutTenantForeignKeyIsNotAnchored(): void
    {
        $this->createTable('graph_unanchored_alpha', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->unique(['tenant_id', 'id']);
            $table->foreignUuid('beta_id');
            $table->sameTenantForeign('graph_unanchored_beta', 'beta_id');
        });
        $this->createTable('graph_unanchored_beta', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->unique(['tenant_id', 'id']);
            $table->foreignUuid('alpha_id');
            $table->sameTenantForeign('graph_unanchored_alpha', 'alpha_id');
        });

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('is not tied to [tenants.id]');

        $this->graph()->tables();
    }

    /**
     * Assert exempt tables may keep or leave out the tenant foreign key.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testForeignKeyExemptTablesAreAccepted(): void
    {
        $this->createTable('graph_exempt_unkeyed', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->index(['tenant_id', 'id']);
        });
        $this->createOwnedTable('graph_exempt_keyed');

        foreach (['graph_exempt_unkeyed', 'graph_exempt_keyed'] as $table) {
            $this->policies()->register('test', new TenantTablePolicy(
                table: $table,
                tenantForeignKeyExempt: true,
            ));
        }

        $tables = array_column($this->graph()->tables(), 'table');

        $this->assertContains('graph_exempt_unkeyed', $tables);
        $this->assertContains('graph_exempt_keyed', $tables);
    }

    /**
     * Assert every tenant-owned table needs an index that finds all of a tenant's rows.
     */
    #[DataProvider('tablesWithoutATenantIndex')]
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testTenantOwnedTablesRequireATenantIndex(Closure $ownership): void
    {
        $this->createOwnedTable('graph_anchor_parents', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id']);
        });
        $this->createTable('graph_unindexed_records', function (Blueprint $table) use ($ownership): void {
            $table->uuid('id')->primary();
            $table->timestamp('pending_at')->nullable();
            $ownership($table);
        });

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            '[graph_unindexed_records] has no non-partial index starting with tenant_id',
        );

        $this->graph()->tables();
    }

    /**
     * Provide tenant-owned tables whose indexes cannot find all of a tenant's rows.
     *
     * @return iterable<string, array{Closure(Blueprint): void}>
     */
    public static function tablesWithoutATenantIndex(): iterable
    {
        yield 'tenant key, tenant not first' => [static function (Blueprint $table): void {
            $table->tenantUuid(indexed: false);
            $table->index(['id', 'tenant_id']);
        }];
        yield 'same-tenant key' => [static function (Blueprint $table): void {
            $table->uuid('tenant_id');
            $table->foreignUuid('parent_id');
            $table->sameTenantForeign('graph_anchor_parents', 'parent_id');
        }];
        yield 'partial index' => [static function (Blueprint $table): void {
            $table->tenantUuid(indexed: false);
            $table->index(['tenant_id', 'id'])->whereNotNull('pending_at');
        }];
        yield 'expression before tenant key' => [static function (Blueprint $table): void {
            $table->tenantUuid(indexed: false);
            $table->rawIndex('lower(id), tenant_id', 'expression_leading');
        }];
    }

    public function testTenantLeadingExpressionIndexIsAccepted(): void
    {
        $this->createTable('graph_expression_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid(indexed: false);
            $table->rawIndex('tenant_id, lower(id)', 'tenant_leading_expression');
        });

        $this->assertContains('graph_expression_records', array_column($this->graph()->tables(), 'table'));
    }

    /**
     * Assert an owned table cannot also be declared global.
     */
    #[DataProvider('globalDeclarations')]
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testOwnedAndGlobalClassificationIsRejected(bool $registered): void
    {
        $this->createOwnedTable('graph_contradiction');

        if ($registered) {
            $this->policies()->registerGlobal('test', 'graph_contradiction');
        } else {
            $this->addGlobalTable('graph_contradiction');
        }

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            '[graph_contradiction] has tenant ownership but is also declared as a global table',
        );

        $this->graph()->tables();
    }

    /**
     * Provide configured and registered global declarations.
     *
     * @return iterable<string, array{bool}>
     */
    public static function globalDeclarations(): iterable
    {
        yield 'configured' => [false];
        yield 'registered' => [true];
    }

    /**
     * Assert declared global references become typed node metadata.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testGlobalReferencesAreValidatedAndAttached(): void
    {
        $this->createTable('graph_currencies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedSmallInteger('code')->unique();
            $table->string('label');
            $table->string('symbol')->nullable();
        });
        $this->createOwnedTable('graph_invoices', function (Blueprint $table): void {
            $table->unsignedSmallInteger('currency_code');
            $table->foreign('currency_code')
                ->references('code')
                ->on('graph_currencies');
        });
        $this->addGlobalTable('graph_currencies');
        config()->set('tenancy.schema.global_references', [[
            'table' => 'graph_invoices',
            'columns' => ['currency_code'],
            'foreign_table' => 'graph_currencies',
            'foreign_columns' => ['code'],
            'compatibility_columns' => ['symbol', 'label'],
        ]]);

        $node = $this->archiveNode('graph_invoices');

        $this->assertEquals([
            new TenantGlobalReference(
                table: 'graph_invoices',
                columns: ['currency_code'],
                foreignTable: 'graph_currencies',
                foreignColumns: ['code'],
                compatibilityColumns: ['label', 'symbol'],
                targetIdentityColumns: [
                    'code' => [
                        'name' => 'code',
                        'type' => 'integer',
                        'type_name' => 'integer',
                        'nullable' => false,
                    ],
                ],
                targetCompatibilityColumns: [
                    'label' => [
                        'name' => 'label',
                        'type' => 'varchar',
                        'type_name' => 'varchar',
                        'nullable' => false,
                    ],
                    'symbol' => [
                        'name' => 'symbol',
                        'type' => 'varchar',
                        'type_name' => 'varchar',
                        'nullable' => true,
                    ],
                ],
            ),
        ], $node->globalReferences);
    }

    /**
     * Assert an integration-registered global table is classified and referenceable.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testRegisteredGlobalTablesAreClassifiedAndReferenceable(): void
    {
        $this->createTable('graph_registered_catalogs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });
        $this->createOwnedTable('graph_registered_items', function (Blueprint $table): void {
            $table->uuid('catalog_id');
            $table->foreign('catalog_id')
                ->references('id')
                ->on('graph_registered_catalogs');
        });
        $this->policies()->registerGlobal('test', 'graph_registered_catalogs');
        config()->set('tenancy.schema.global_references', [[
            'table' => 'graph_registered_items',
            'columns' => ['catalog_id'],
            'foreign_table' => 'graph_registered_catalogs',
            'foreign_columns' => ['id'],
        ]]);

        $this->assertNotContains(
            'graph_registered_catalogs',
            $this->graph()->unclassifiedTables(),
        );
        $this->assertSame(
            ['graph_registered_catalogs'],
            array_column(
                $this->archiveNode('graph_registered_items')->globalReferences,
                'foreignTable',
            ),
        );
    }

    /**
     * Assert an owned-to-global foreign key is allowed for ownership operations but requires a declaration for archives.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testUndeclaredGlobalReferenceIsRejectedForArchives(): void
    {
        $this->createTable('graph_catalogs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });
        $this->createOwnedTable('graph_catalog_items', function (Blueprint $table): void {
            $table->uuid('catalog_id');
            $table->foreign('catalog_id')
                ->references('id')
                ->on('graph_catalogs');
        });
        $this->addGlobalTable('graph_catalogs');

        $this->assertContains(
            'graph_catalog_items',
            array_column($this->graph()->tables(), 'table'),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            '[graph_catalog_items] references global table [graph_catalogs] without a matching',
        );

        $this->graph()->archiveTables();
    }

    /**
     * Assert nullable UUID morphs become typed dependency metadata.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testGlobalMorphsAreValidatedAndAttached(): void
    {
        $this->createTable('graph_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('display_name');
            $table->string('email')->nullable();
        });
        $this->createOwnedTable('graph_approvals', function (Blueprint $table): void {
            $table->nullableUuidMorphs('approver');
        });
        $this->addGlobalTable('graph_users');
        config()->set('tenancy.schema.global_morphs', [[
            'table' => 'graph_approvals',
            'morph' => 'approver',
            'alias' => 'user',
            'target_table' => 'graph_users',
            'target_key' => 'id',
            'compatibility_columns' => ['email', 'display_name'],
        ]]);

        $node = $this->archiveNode('graph_approvals');

        $this->assertEquals([
            new TenantGlobalMorph(
                table: 'graph_approvals',
                morph: 'approver',
                alias: 'user',
                targetTable: 'graph_users',
                targetKey: 'id',
                compatibilityColumns: ['display_name', 'email'],
                targetKeyMetadata: [
                    'name' => 'id',
                    'type' => 'varchar',
                    'type_name' => 'varchar',
                    'nullable' => false,
                ],
                targetCompatibilityColumns: [
                    'display_name' => [
                        'name' => 'display_name',
                        'type' => 'varchar',
                        'type_name' => 'varchar',
                        'nullable' => false,
                    ],
                    'email' => [
                        'name' => 'email',
                        'type' => 'varchar',
                        'type_name' => 'varchar',
                        'nullable' => true,
                    ],
                ],
            ),
        ], $node->globalMorphs);
    }

    /**
     * Assert shared morph aliases compare canonical compatibility sets.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testSharedMorphAliasesAcceptOppositeCompatibilityOrder(): void
    {
        $this->createTable('graph_members', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('display_name');
            $table->string('email');
        });
        $this->createOwnedTable('graph_comments', function (Blueprint $table): void {
            $table->uuidMorphs('author');
        });
        $this->createOwnedTable('graph_revisions', function (Blueprint $table): void {
            $table->uuidMorphs('author');
        });
        $this->addGlobalTable('graph_members');
        config()->set('tenancy.schema.global_morphs', [
            [
                'table' => 'graph_comments',
                'morph' => 'author',
                'alias' => 'member',
                'target_table' => 'graph_members',
                'target_key' => 'id',
                'compatibility_columns' => ['email', 'display_name'],
            ],
            [
                'table' => 'graph_revisions',
                'morph' => 'author',
                'alias' => 'member',
                'target_table' => 'graph_members',
                'target_key' => 'id',
                'compatibility_columns' => ['display_name', 'email'],
            ],
        ]);

        $nodes = $this->graph()->archiveTables();

        foreach (['graph_comments', 'graph_revisions'] as $table) {
            $morph = $this->findNode($nodes, $table)->globalMorphs[0];

            $this->assertSame(
                ['display_name', 'email'],
                $morph->compatibilityColumns,
            );
            $this->assertSame(
                ['display_name', 'email'],
                array_keys($morph->targetCompatibilityColumns),
            );
        }
    }

    /**
     * Assert morph columns use a coherent nullable UUID pair.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testGlobalMorphColumnsMustHaveMatchingNullability(): void
    {
        $this->createTable('graph_actors', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });
        $this->createOwnedTable('graph_reviews', function (Blueprint $table): void {
            $table->string('reviewer_type')->nullable();
            $table->uuid('reviewer_id');
            $table->index(['reviewer_type', 'reviewer_id']);
        });
        $this->addGlobalTable('graph_actors');
        config()->set('tenancy.schema.global_morphs', [[
            'table' => 'graph_reviews',
            'morph' => 'reviewer',
            'alias' => 'actor',
            'target_table' => 'graph_actors',
            'target_key' => 'id',
        ]]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must both be nullable or both be non-null',
        );

        $this->graph()->archiveTables();
    }

    /**
     * Assert portable keys support stable natural integer components.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testDeclaredPortableNaturalKeyIsAccepted(): void
    {
        $this->createTable('graph_codes', function (Blueprint $table): void {
            $table->tenantUuid();
            $table->unsignedSmallInteger('code');
            $table->primary(['tenant_id', 'code']);
        });
        $this->policies()->register(
            'test',
            new TenantTablePolicy(
                table: 'graph_codes',
                portableKey: ['tenant_id', 'code'],
            ),
        );

        $node = $this->archiveNode('graph_codes');

        $this->assertSame(['tenant_id', 'code'], $node->portableKey);
        $this->assertSame(
            ['tenant_id', 'code'],
            $node->effectivePortableKey(),
        );
    }

    /**
     * Assert portable-key uniqueness is independent of index column order.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testPortableKeyAcceptsReversedUniqueIndexOrder(): void
    {
        $this->createOwnedTable('graph_reversed_codes', function (Blueprint $table): void {
            $table->string('code');
            $table->unique(['code', 'tenant_id']);
        });
        $this->policies()->register(
            'test',
            new TenantTablePolicy(
                table: 'graph_reversed_codes',
                portableKey: ['tenant_id', 'code'],
            ),
        );

        $this->assertSame(['tenant_id', 'code'], $this->archiveNode('graph_reversed_codes')->portableKey);
    }

    /**
     * Assert portable-key indexes cannot carry extra columns.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testPortableKeyRejectsUniqueIndexWithExtraColumns(): void
    {
        $this->createOwnedTable('graph_extended_codes', function (Blueprint $table): void {
            $table->string('code');
            $table->string('region');
            $table->unique(['tenant_id', 'code', 'region']);
        });
        $this->policies()->register(
            'test',
            new TenantTablePolicy(
                table: 'graph_extended_codes',
                portableKey: ['tenant_id', 'code'],
            ),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'unique or primary index over exactly the same column set',
        );

        $this->graph()->archiveTables();
    }

    /**
     * Assert a unique index limited to live rows is not a portable identity.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testPortableKeyRejectsPartialUniqueIndex(): void
    {
        $this->createOwnedTable('graph_live_codes', function (Blueprint $table): void {
            $table->string('code');
            $table->softDeletes();
        });
        DB::statement(
            'create unique index graph_live_codes_code_unique on graph_live_codes (tenant_id, code) where deleted_at is null',
        );
        $this->policies()->register(
            'test',
            new TenantTablePolicy(
                table: 'graph_live_codes',
                portableKey: ['tenant_id', 'code'],
            ),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must have a non-partial unique or primary index over exactly the same column set',
        );

        $this->graph()->archiveTables();
    }

    /**
     * Assert ownership accepts incrementing primary keys while archive validation rejects them.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testArchiveValidationRejectsIncrementingIdWhileOwnershipAcceptsIt(): void
    {
        $this->createTable('graph_legacy_rows', function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
        });

        $this->assertContains(
            'graph_legacy_rows',
            array_column($this->graph()->tables(), 'table'),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('auto-increment column [graph_legacy_rows.id]');

        $this->graph()->archiveTables();
    }

    /**
     * Assert an exported table with an auto-increment column is rejected even with an alternate portable key.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testArchiveRejectsAutoIncrementColumnEvenWithAlternatePortableKey(): void
    {
        $this->createTable('graph_alt_key_rows', function (Blueprint $table): void {
            $table->id();
            $table->uuid('external_id')->unique();
            $table->tenantUuid();
        });
        $this->policies()->register(
            'test',
            new TenantTablePolicy(
                table: 'graph_alt_key_rows',
                portableKey: ['external_id'],
            ),
        );

        $this->assertContains(
            'graph_alt_key_rows',
            array_column($this->graph()->tables(), 'table'),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('auto-increment column [graph_alt_key_rows.id]');

        $this->graph()->archiveTables();
    }

    /**
     * Assert an export-excluded table may keep an auto-increment column.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testArchiveAllowsAutoIncrementColumnOnExportExcludedTable(): void
    {
        $this->createTable('graph_excluded_inc_rows', function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
        });
        $this->policies()->register(
            'test',
            new TenantTablePolicy(
                table: 'graph_excluded_inc_rows',
                exportExcluded: true,
            ),
        );

        $this->assertTrue($this->archiveNode('graph_excluded_inc_rows')->exportExcluded);
    }

    /**
     * Assert an implicit portable key rejects a non-incrementing integer id without an explicit portable key.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testImplicitPortableKeyRejectsNonIncrementingIntegerId(): void
    {
        $this->createTable('graph_manual_int_rows', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->unique();
            $table->tenantUuid();
        });

        $this->assertContains(
            'graph_manual_int_rows',
            array_column($this->graph()->tables(), 'table'),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            '[graph_manual_int_rows.id] must be a non-null UUID column',
        );

        $this->graph()->archiveTables();
    }

    /**
     * Assert nullable self-reference metadata excludes tenant ownership.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testNullableSelfReferencesRecordOnlyClearableColumns(): void
    {
        $this->createOwnedTable('graph_categories', function (Blueprint $table): void {
            $table->uuid('parent_id')->nullable();
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign(
                'graph_categories',
                'parent_id',
            );
        });

        $node = $this->node('graph_categories');

        $this->assertSame('sqlite', $node->driver);
        $this->assertSame(
            [['parent_id']],
            $node->deferredReferences,
        );
        $this->assertSame(['parent_id'], $node->deferredColumns());
    }

    /**
     * Assert a nullable cross-table direction breaks a dependency cycle.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testNullableCrossTableReferenceBreaksCycle(): void
    {
        $this->createOwnedTable('graph_cycle_users', function (Blueprint $table): void {
            $table->uuid('current_team_id')->nullable();
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign(
                'graph_cycle_teams',
                'current_team_id',
            );
        });
        $this->createOwnedTable('graph_cycle_teams', function (Blueprint $table): void {
            $table->uuid('owner_id');
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign(
                'graph_cycle_users',
                'owner_id',
            );
        });

        $nodes = $this->graph()->tables();

        $this->assertLessThan(
            array_search('graph_cycle_teams', array_column($nodes, 'table'), true),
            array_search('graph_cycle_users', array_column($nodes, 'table'), true),
        );
        $this->assertSame(
            [['current_team_id']],
            $this->findNode($nodes, 'graph_cycle_users')->deferredReferences,
        );
        $this->assertSame(
            [],
            $this->findNode($nodes, 'graph_cycle_teams')->deferredReferences,
        );
    }

    /**
     * Assert overlapping deferred references produce one execution union.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testOverlappingDeferredReferencesProduceUniqueColumnUnion(): void
    {
        $this->createOwnedTable('graph_union_alpha', function (Blueprint $table): void {
            $table->uuid('beta_id')->nullable();
            $table->uuid('beta_kind_id')->nullable();
            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'beta_id'])
                ->references(['tenant_id', 'id'])
                ->on('graph_union_beta');
            $table->foreign([
                'tenant_id',
                'beta_id',
                'beta_kind_id',
            ])->references([
                'tenant_id',
                'id',
                'kind_id',
            ])->on('graph_union_beta');
        });
        $this->createOwnedTable('graph_union_beta', function (Blueprint $table): void {
            $table->uuid('kind_id');
            $table->uuid('alpha_id');
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'id', 'kind_id']);
            $table->sameTenantForeign('graph_union_alpha', 'alpha_id');
        });

        $node = $this->node('graph_union_alpha');

        $this->assertSame(
            [
                ['beta_id'],
                ['beta_id', 'beta_kind_id'],
            ],
            $node->deferredReferences,
        );
        $this->assertSame(
            ['beta_id', 'beta_kind_id'],
            $node->deferredColumns(),
        );
    }

    /**
     * Assert a deferred column may also participate in an ordered FK.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testDeferredColumnMayBeSharedWithNonDeferredForeignKey(): void
    {
        $this->createOwnedTable('graph_shared_parents', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id']);
        });
        $this->createOwnedTable('graph_shared_nodes', function (Blueprint $table): void {
            $table->uuid('parent_id')->nullable();
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign('graph_shared_nodes', 'parent_id');
            $table->sameTenantForeign('graph_shared_parents', 'parent_id');
        });

        $nodes = $this->graph()->tables();
        $node = $this->findNode($nodes, 'graph_shared_nodes');

        $this->assertSame([['parent_id']], $node->deferredReferences);
        $this->assertSame(['parent_id'], $node->deferredColumns());
        $this->assertLessThan(
            array_search(
                'graph_shared_nodes',
                array_column($nodes, 'table'),
                true,
            ),
            array_search(
                'graph_shared_parents',
                array_column($nodes, 'table'),
                true,
            ),
        );
    }

    /**
     * Assert an all-non-null cross-table cycle is rejected.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testNonNullCrossTableCycleIsRejected(): void
    {
        $this->createOwnedTable('graph_cycle_alpha', function (Blueprint $table): void {
            $table->uuid('beta_id');
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign('graph_cycle_beta', 'beta_id');
        });
        $this->createOwnedTable('graph_cycle_beta', function (Blueprint $table): void {
            $table->uuid('alpha_id');
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign('graph_cycle_alpha', 'alpha_id');
        });

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'Make every foreign key in one cycle direction nullable',
        );

        $this->graph()->tables();
    }

    /**
     * Assert every parallel foreign key in a deferred direction is nullable.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testParallelNonNullReferencePreventsCycleBreak(): void
    {
        $this->createOwnedTable('graph_parallel_alpha', function (Blueprint $table): void {
            $table->uuid('optional_beta_id')->nullable();
            $table->uuid('required_beta_id');
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign(
                'graph_parallel_beta',
                'optional_beta_id',
            );
            $table->sameTenantForeign(
                'graph_parallel_beta',
                'required_beta_id',
            );
        });
        $this->createOwnedTable('graph_parallel_beta', function (Blueprint $table): void {
            $table->uuid('alpha_id');
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign(
                'graph_parallel_alpha',
                'alpha_id',
            );
        });

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'Make every foreign key in one cycle direction nullable',
        );

        $this->graph()->tables();
    }

    /**
     * Assert overlapping cycles derive the same deferred set every time.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testCycleDeferralIsDeterministic(): void
    {
        $this->createOwnedTable('graph_deterministic_alpha', function (Blueprint $table): void {
            $table->uuid('beta_id')->nullable();
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign(
                'graph_deterministic_beta',
                'beta_id',
            );
        });
        $this->createOwnedTable('graph_deterministic_beta', function (Blueprint $table): void {
            $table->uuid('alpha_id');
            $table->uuid('gamma_id')->nullable();
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign(
                'graph_deterministic_alpha',
                'alpha_id',
            );
            $table->sameTenantForeign(
                'graph_deterministic_gamma',
                'gamma_id',
            );
        });
        $this->createOwnedTable('graph_deterministic_gamma', function (Blueprint $table): void {
            $table->uuid('beta_id');
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign(
                'graph_deterministic_beta',
                'beta_id',
            );
        });

        $first = $this->graphFacts($this->graph()->tables());
        $second = $this->graphFacts($this->reorderedGraph()->tables());

        $this->assertSame($first, $second);
        $this->assertSame(
            [
                'graph_deterministic_alpha' => [['beta_id']],
                'graph_deterministic_beta' => [['gamma_id']],
                'graph_deterministic_gamma' => [],
            ],
            array_filter(
                $first['deferred'],
                static fn (string $table): bool => str_starts_with(
                    $table,
                    'graph_deterministic_',
                ),
                ARRAY_FILTER_USE_KEY,
            ),
        );
    }

    public function testGeneratedColumnsAreLeftOutOfArchives(): void
    {
        $this->createOwnedTable('graph_generated_labels', function (Blueprint $table): void {
            $table->string('label');
            $table->string('label_key')->storedAs('lower(label)');
        });
        $withGenerated = $this->node('graph_generated_labels');

        Schema::drop('graph_generated_labels');
        $this->createOwnedTable('graph_generated_labels', function (Blueprint $table): void {
            $table->string('label');
        });
        $fingerprint = $this->app->make(TenantArchiveSchemaFingerprint::class);

        $this->assertSame(['id', 'label', 'tenant_id'], array_keys($withGenerated->columns));
        $this->assertSame(
            $fingerprint->fingerprint([$this->node('graph_generated_labels')]),
            $fingerprint->fingerprint([$withGenerated]),
        );
    }

    public function testGeneratedDefaultIdentityIsRejected(): void
    {
        $this->createTable('graph_generated_identities', function (Blueprint $table): void {
            $table->uuid('source_id');
            $table->uuid('id')->storedAs('source_id');
            $table->tenantUuid();
            $table->unique('id');
        });

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'portable key column [graph_generated_identities.id] must not be generated',
        );

        $this->graph()->archiveTables();
    }

    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testCycleIsBrokenThroughAWritableReferenceInsteadOfAGeneratedOne(): void
    {
        $this->createOwnedTable('graph_generated_alpha', function (Blueprint $table): void {
            $table->uuid('beta_id')->nullable();
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign('graph_generated_beta', 'beta_id');
        });
        $this->createOwnedTable('graph_generated_beta', function (Blueprint $table): void {
            $table->uuid('alpha_source_id')->nullable();
            $table->uuid('alpha_id')->nullable()->storedAs('alpha_source_id');
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign('graph_generated_alpha', 'alpha_id');
        });

        $nodes = $this->graph()->tables();

        $this->assertSame([['beta_id']], $this->findNode($nodes, 'graph_generated_alpha')->deferredReferences);
        $this->assertSame([], $this->findNode($nodes, 'graph_generated_beta')->deferredReferences);
    }

    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testCycleBreakableOnlyThroughAGeneratedReferenceIsRejected(): void
    {
        $this->createOwnedTable('graph_generated_alpha', function (Blueprint $table): void {
            $table->uuid('beta_id');
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign('graph_generated_beta', 'beta_id');
        });
        $this->createOwnedTable('graph_generated_beta', function (Blueprint $table): void {
            $table->uuid('alpha_source_id')->nullable();
            $table->uuid('alpha_id')->nullable()->storedAs('alpha_source_id');
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign('graph_generated_alpha', 'alpha_id');
        });

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'Make every foreign key in one cycle direction nullable and free of generated columns',
        );

        $this->graph()->tables();
    }

    /**
     * Assert non-null self-references cannot enter data operations.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    #[TestWith(['graph_nodes'])]
    #[TestWith(['99'])]
    public function testNonNullSelfReferenceIsRejected(string $tableName): void
    {
        $this->createOwnedTable($tableName, function (Blueprint $table) use ($tableName): void {
            $table->uuid('parent_id');
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign($tableName, 'parent_id');
        });

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            "self-reference on tenant-owned table [{$tableName}] must be nullable",
        );

        $this->graph()->tables();
    }

    /**
     * Assert owned business references carry tenant identity.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testSimpleOwnedForeignKeyIsRejected(): void
    {
        $this->createOwnedTable('graph_projects', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id']);
        });
        $this->createOwnedTable('graph_tasks', function (Blueprint $table): void {
            $table->uuid('project_id');
            $table->foreign('project_id')
                ->references('id')
                ->on('graph_projects');
        });

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('Use sameTenantForeign()');

        $this->graph()->tables();
    }

    /**
     * Assert exported rows cannot depend on omitted tenant-owned rows.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testExportedSourceCannotReferenceExportExcludedTarget(): void
    {
        $this->createOwnedTable('graph_excluded_targets', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id']);
        });
        $this->createOwnedTable('graph_exported_sources', function (Blueprint $table): void {
            $table->uuid('target_id');
            $table->sameTenantForeign(
                'graph_excluded_targets',
                'target_id',
            );
        });
        $this->policies()->register(
            'test',
            new TenantTablePolicy(
                table: 'graph_excluded_targets',
                exportExcluded: true,
            ),
        );

        $this->assertContains(
            'graph_exported_sources',
            array_column($this->graph()->tables(), 'table'),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'Export [graph_excluded_targets], exclude [graph_exported_sources]',
        );

        $this->graph()->archiveTables();
    }

    /**
     * Assert omitted source rows may reference either archive class.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testExportExcludedSourceMayReferenceAnyOwnedTarget(): void
    {
        $this->createOwnedTable('graph_exported_targets', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id']);
        });
        $this->createOwnedTable('graph_other_excluded_targets', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id']);
        });
        $this->createOwnedTable('graph_excluded_sources', function (Blueprint $table): void {
            $table->uuid('exported_target_id');
            $table->uuid('excluded_target_id');
            $table->sameTenantForeign(
                'graph_exported_targets',
                'exported_target_id',
            );
            $table->sameTenantForeign(
                'graph_other_excluded_targets',
                'excluded_target_id',
            );
        });

        foreach ([
            'graph_other_excluded_targets',
            'graph_excluded_sources',
        ] as $table) {
            $this->policies()->register(
                'test',
                new TenantTablePolicy(
                    table: $table,
                    exportExcluded: true,
                ),
            );
        }

        $node = $this->node('graph_excluded_sources');
        $foreignTables = array_column($node->foreignKeys, 'foreign_table');

        $this->assertTrue($node->exportExcluded);
        $this->assertContains('graph_exported_targets', $foreignTables);
        $this->assertContains('graph_other_excluded_targets', $foreignTables);
    }

    /**
     * Assert policy registration has one owner.
     */
    public function testTablePolicyRejectsDuplicateOwners(): void
    {
        $policy = new TenantTablePolicy('tenant_domains');
        $registrar = new TenantTablePolicyRegistrar($this->app->make(Repository::class));
        $registrar->register('core', $policy);

        try {
            $registrar->register('application', $policy);

            $this->fail('The duplicate table-policy owner should have thrown.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString(
                '[core]',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                '[application]',
                $exception->getMessage(),
            );
        }
    }

    /**
     * Assert global table registration has one owner.
     */
    public function testGlobalTableRegistrationRejectsDuplicateOwners(): void
    {
        $registrar = new TenantTablePolicyRegistrar($this->app->make(Repository::class));
        $registrar->registerGlobal('core', 'graph_shared_registry');

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'global table [graph_shared_registry] is registered by both [core] and [application]',
        );

        $registrar->registerGlobal('application', 'graph_shared_registry');
    }

    /**
     * Assert a policy for a missing table names the migration remedy.
     */
    public function testTablePolicyRequiresAnExistingTable(): void
    {
        $this->policies()->register(
            'test',
            new TenantTablePolicy('graph_missing_policy_table'),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            '[graph_missing_policy_table] names a table that does not exist',
        );
        $this->expectExceptionMessage('Run the migration');

        $this->graph()->tables();
    }

    public function testOptionalPoliciesSkipMissingTablesButValidateInstalledTables(): void
    {
        $this->policies()->register(
            'test',
            new TenantTablePolicy('graph_optional_table', optional: true),
        );
        $this->assertNotContains('graph_optional_table', array_column($this->graph()->tables(), 'table'));

        $this->createOwnedTable('graph_optional_table');
        $this->assertContains('graph_optional_table', array_column($this->graph()->tables(), 'table'));
        Schema::drop('graph_optional_table');
        $this->createTable('graph_optional_table', fn (Blueprint $table) => $table->uuid('id')->primary());

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('[graph_optional_table] names a table without direct tenant ownership');

        $this->graph()->tables();
    }

    /**
     * Assert a policy for a global table names the tenant-ownership remedy.
     */
    public function testTablePolicyRequiresDirectTenantOwnership(): void
    {
        $this->createTable('graph_unowned_policy_table', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });
        $this->policies()->register(
            'test',
            new TenantTablePolicy('graph_unowned_policy_table'),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            '[graph_unowned_policy_table] names a table without direct tenant ownership',
        );
        $this->expectExceptionMessage(
            'non-null tenant_id foreign key',
        );

        $this->graph()->tables();
    }

    /**
     * Assert via-model policies name a model for the same table.
     */
    public function testViaModelPolicyIsValidated(): void
    {
        $this->createOwnedTable('graph_via_model');
        $this->policies()->register(
            'test',
            new TenantTablePolicy(
                table: 'graph_via_model',
                purge: PurgeStrategy::ViaModel,
                purgeModel: GraphWrongTableModel::class,
            ),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'uses table [graph_wrong_table], not registered table [graph_via_model]',
        );

        $this->graph()->tables();
    }

    /**
     * Assert via-model policies use the connection whose schema was inspected.
     */
    public function testViaModelPolicyRequiresTheGraphConnection(): void
    {
        $this->createOwnedTable('graph_via_model_connection');
        $this->policies()->register(
            'test',
            new TenantTablePolicy(
                table: 'graph_via_model_connection',
                purge: PurgeStrategy::ViaModel,
                purgeModel: GraphWrongConnectionModel::class,
            ),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'effective connection [tenant-registry] does not match inspected graph connection [testing]',
        );

        $this->graph()->tables();
    }

    /**
     * Assert transformer policies implement the public contract.
     */
    public function testTransformerPolicyIsValidated(): void
    {
        $this->createOwnedTable('graph_transformer');
        $this->policies()->register(
            'test',
            new TenantTablePolicy(
                table: 'graph_transformer',
                transformer: stdClass::class,
            ),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(TenantTableTransformer::class);

        $this->graph()->archiveTables();
    }

    /**
     * Assert transformer policies declare a non-empty archive version.
     */
    public function testTransformerPolicyRequiresVersion(): void
    {
        $this->createOwnedTable('graph_unversioned_transformer');
        $this->policies()->register(
            'test',
            new TenantTablePolicy(
                table: 'graph_unversioned_transformer',
                transformer: GraphUnversionedTransformer::class,
            ),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must return a non-empty archive projection version',
        );

        $this->graph()->archiveTables();
    }

    /**
     * Assert schema inspection handles connection table prefixes once.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testPrefixedConnectionUsesLogicalTableNames(): void
    {
        $defaultConnection = config('database.default');
        $database = $this->app->make(DatabaseManager::class);
        $database->purge('graph_prefixed');

        try {
            // The tenant model and application default must name the same connection.
            config()->set([
                'database.default' => 'graph_prefixed',
                'database.connections.graph_prefixed' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                    'prefix' => 'graph_prefix_',
                    'foreign_key_constraints' => true,
                ],
                'tenancy.tenant_model' => GraphPrefixedTenant::class,
                'tenancy.schema.global_tables' => [],
            ]);
            $connection = $database->connection('graph_prefixed');
            $schema = $connection->getSchemaBuilder();

            // Unrelated out-of-prefix tables — including a bare `tenants` table — must not impersonate the root or trigger warnings.
            $connection->statement('create table tenants (id integer primary key)');
            $connection->statement('create table oauth_clients (id integer primary key)');
            // In-prefix candidate before the root exists is ignored until the root table exists.
            $connection->statement('create table graph_prefix_before_root (id integer primary key)');

            $config = $this->app->make(Repository::class);
            $registrar = new TenantTablePolicyRegistrar($config);
            $graph = new TenantTableGraph(
                $database,
                $config,
                $registrar,
                $this->app,
                new FrameworkGlobalTables($config),
            );

            $this->assertSame([], $graph->unclassifiedTables());

            $connection->statement('drop table graph_prefix_before_root');

            try {
                $graph->tables();
                $this->fail('Expected bare out-of-prefix tenants table not to satisfy the prefixed root.');
            } catch (MisconfigurationException $exception) {
                $this->assertStringContainsString('tenant root table [tenants] does not exist', $exception->getMessage());
            }

            $schema->create('tenants', function (Blueprint $table): void {
                $table->uuid('id')->primary();
            });

            $this->assertSame([], $graph->unclassifiedTables());

            $schema->create('users', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignUuid('tenant_id')->index();
                $table->foreign('tenant_id')
                    ->references('id')
                    ->on('tenants');
            });
            // Alphabetically earlier owned table referencing uppercase SQLite spelling of declared `graph_prefix_tenants`:
            // owned tables cannot skip unresolved targets, proving the SQLite case map is built before FK inspection.
            $connection->statement('create table graph_prefix_a_records (id varchar primary key not null, tenant_id varchar not null, foreign key (tenant_id) references GRAPH_PREFIX_TENANTS(id))');
            $connection->statement('create index graph_prefix_a_records_tenant_idx on graph_prefix_a_records (tenant_id)');

            // SQLite table declared with a differently cased ASCII prefix (`Graph_Prefix_`) is reachable under `graph_prefix_`.
            $connection->statement('create table Graph_Prefix_mixed_records (id varchar primary key not null, tenant_id varchar not null, unique (tenant_id, id), foreign key (tenant_id) references graph_prefix_tenants(id))');
            $connection->statement('create index graph_prefix_mixed_records_tenant_idx on Graph_Prefix_mixed_records (tenant_id)');
            $connection->statement('create table graph_prefix_mixed_notes (id varchar primary key not null, tenant_id varchar not null, record_id varchar not null, foreign key (tenant_id, record_id) references Graph_Prefix_mixed_records(tenant_id, id))');
            $connection->statement('create index graph_prefix_mixed_notes_tenant_idx on graph_prefix_mixed_notes (tenant_id)');
            $connection->statement('create table Graph_Prefix_mixed_unclassified (id integer primary key)');

            // A bare shared table (`users`) alongside an identically named prefixed owned table (`graph_prefix_users`).
            config()->set('tenancy.schema.global_tables', ['audit_records']);
            $connection->statement('create table users (id integer primary key)');
            $connection->statement('create table graph_prefix_audit_records (id integer primary key, user_id integer references users(id))');

            $this->assertSame(['mixed_unclassified'], $graph->unclassifiedTables());
            $connection->statement('drop table Graph_Prefix_mixed_unclassified');

            $this->assertSame([], $graph->unclassifiedTables());
            $this->assertSame(
                ['tenants', 'a_records', 'mixed_records', 'mixed_notes', 'users'],
                array_column($graph->tables(), 'table'),
            );
            $this->assertSame(
                ['tenants', 'a_records', 'mixed_records', 'mixed_notes', 'users'],
                array_column($graph->archiveTables(), 'table'),
            );

            // A prefixed global table referencing an owned table in different ASCII case on SQLite must still be caught.
            config()->set('tenancy.schema.global_tables', ['audit_records', 'bad_global']);
            $connection->statement('create table graph_prefix_bad_global (id integer primary key, record_id text references GRAPH_PREFIX_A_RECORDS(id))');

            try {
                $graph->tables();
                $this->fail('Expected SQLite uppercase global-to-owned foreign key to be rejected.');
            } catch (MisconfigurationException $exception) {
                $this->assertStringContainsString('global table [bad_global] references tenant-owned table [a_records]', $exception->getMessage());
            } finally {
                $connection->statement('drop table graph_prefix_bad_global');
                config()->set('tenancy.schema.global_tables', ['audit_records']);
            }

            // An out-of-prefix table with an inbound FK (including ON DELETE CASCADE and differently cased declared prefix) must be rejected.
            $connection->statement('create table external_audit (id integer primary key, record_id text references GRAPH_PREFIX_MIXED_RECORDS(id) on delete cascade)');

            try {
                $graph->tables();
                $this->fail('Expected inbound out-of-prefix foreign key into tenant-owned table to be rejected.');
            } catch (MisconfigurationException $exception) {
                $this->assertStringContainsString('external table [external_audit] references tenant-owned table [mixed_records]', $exception->getMessage());
            } finally {
                $connection->statement('drop table external_audit');
            }

            // An in-prefix owned table referencing an out-of-prefix table must fail rather than alias a logical name.
            $connection->statement('create table graph_prefix_leaked (id text primary key, tenant_id text not null, foreign key (tenant_id) references tenants(id))');

            try {
                $graph->tables();
                $this->fail('Expected out-of-prefix foreign key target to be rejected.');
            } catch (MisconfigurationException $exception) {
                $this->assertStringContainsString('out-of-prefix table [tenants]', $exception->getMessage());
            }
        } finally {
            config()->set('database.default', $defaultConnection);
            $database->purge('graph_prefixed');
        }
    }

    /**
     * Assert numeric global table names do not trigger PHP integer array-key coercion errors.
     */
    public function testNumericGlobalAndOwnedTableNamesAreInspectedWithoutIntKeyCoercion(): void
    {
        $this->createTable('42', static function (Blueprint $table): void {
            $table->id();
        });
        $this->createTable('99', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid();
            $table->uuid('parent_id')->nullable();
            $table->unique(['tenant_id', 'id']);
            $table->sameTenantForeign('99', 'parent_id')->nullOnDelete();
        });

        $this->assertContains('42', $this->graph()->unclassifiedTables());

        $this->policies()->registerGlobal('test', '42');

        $globalTables = $this->policies()->globalTables();
        $this->assertContains('42', $globalTables);
        $this->assertContainsOnlyString($globalTables);
        $this->assertNotContains('42', $this->graph()->unclassifiedTables());

        $nodes = $this->graph()->tables();
        $this->assertContains('tenants', array_column($nodes, 'table'));
        $this->assertContains('99', array_column($nodes, 'table'));
    }

    /**
     * Assert declaresGlobal checks only explicit declarations, not weak framework defaults.
     */
    public function testDeclaresGlobalChecksExplicitConfigAndRegistrarOnly(): void
    {
        $config = $this->app->make(Repository::class);
        $registrar = new TenantTablePolicyRegistrar($config);

        $this->assertFalse($registrar->declaresGlobal('jobs'));
        $this->assertFalse($registrar->declaresGlobal('users'));

        $config->set('tenancy.schema.global_tables', ['users']);
        $registrar->registerGlobal('test', 'audit_events');

        $this->assertTrue($registrar->declaresGlobal('users'));
        $this->assertTrue($registrar->declaresGlobal('audit_events'));
        $this->assertFalse($registrar->declaresGlobal('cache'));
    }

    /**
     * Assert packages can register global references and optional entries skip missing tables.
     */
    public function testRegisteredGlobalReferencesValidateAndRespectOptionalSourceTables(): void
    {
        $this->createTable('graph_currencies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code');
        });
        $this->createOwnedTable('graph_invoices', function (Blueprint $table): void {
            $table->uuid('currency_id');
            $table->foreign('currency_id')->references('id')->on('graph_currencies');
        });
        $this->policies()->registerGlobal('test', 'graph_currencies');
        $this->policies()->registerGlobalReference('test', [
            'table' => 'graph_invoices',
            'columns' => ['currency_id'],
            'foreign_table' => 'graph_currencies',
            'foreign_columns' => ['id'],
            'compatibility_columns' => ['code'],
        ]);
        $this->policies()->registerGlobalReference('test', [
            'table' => 'graph_missing_optional_source',
            'columns' => ['currency_id'],
            'foreign_table' => 'graph_currencies',
            'foreign_columns' => ['id'],
        ], optional: true);

        $node = $this->archiveNode('graph_invoices');

        $this->assertCount(1, $node->globalReferences);
        $this->assertSame('graph_currencies', $node->globalReferences[0]->foreignTable);
        $this->assertSame(['code'], $node->globalReferences[0]->compatibilityColumns);

        // Once the optional source table exists, its foreign key is validated strictly.
        $this->createOwnedTable('graph_missing_optional_source', function (Blueprint $table): void {
            $table->uuid('currency_id');
        });

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('global reference from [graph_missing_optional_source] to [graph_currencies] does not match a real foreign key.');

        $this->graph()->archiveTables();
    }

    /**
     * Assert duplicate global references across config and registrar are rejected.
     */
    public function testDuplicateGlobalReferenceAcrossConfigAndRegistrarIsRejected(): void
    {
        $this->createTable('graph_dup_currencies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });
        $this->createOwnedTable('graph_dup_invoices', function (Blueprint $table): void {
            $table->uuid('currency_id');
            $table->foreign('currency_id')->references('id')->on('graph_dup_currencies');
        });
        $this->policies()->registerGlobal('test', 'graph_dup_currencies');
        $declaration = [
            'table' => 'graph_dup_invoices',
            'columns' => ['currency_id'],
            'foreign_table' => 'graph_dup_currencies',
            'foreign_columns' => ['id'],
        ];
        config()->set('tenancy.schema.global_references', [$declaration]);
        $this->policies()->registerGlobalReference('test', $declaration);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('global reference from [graph_dup_invoices] columns [currency_id] is declared more than once (by [config] and [test]).');

        $this->graph()->archiveTables();
    }

    /**
     * Assert malformed optional global references still fail validation even when the source table is absent.
     *
     * @param array<string, mixed> $reference
     */
    #[DataProvider('malformedOptionalGlobalReferenceProvider')]
    public function testMalformedOptionalGlobalReferenceStillFails(array $reference): void
    {
        $this->policies()->registerGlobalReference('test', $reference, optional: true);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('each schema.global_references entry must declare');

        $this->graph()->archiveTables();
    }

    /**
     * Provide structurally invalid optional global references.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function malformedOptionalGlobalReferenceProvider(): iterable
    {
        yield 'empty columns' => [[
            'table' => 'graph_never_created',
            'columns' => [],
            'foreign_table' => 'graph_currencies',
            'foreign_columns' => ['id'],
        ]];
        yield 'mismatched column counts' => [[
            'table' => 'graph_never_created',
            'columns' => ['currency_id', 'code'],
            'foreign_table' => 'graph_currencies',
            'foreign_columns' => ['id'],
        ]];
    }

    /**
     * Assert packages can register global morphs, optional entries skip missing tables, and conflicts fail.
     */
    public function testRegisteredGlobalMorphsValidateAndRespectOptionalSourceTables(): void
    {
        $this->createTable('graph_global_actors', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('email');
        });
        $this->createOwnedTable('graph_audit_logs', function (Blueprint $table): void {
            $table->uuidMorphs('actor');
        });
        $this->policies()->registerGlobal('test', 'graph_global_actors');
        $this->policies()->registerGlobalMorph('test', [
            'table' => 'graph_audit_logs',
            'morph' => 'actor',
            'alias' => 'actor',
            'target_table' => 'graph_global_actors',
            'target_key' => 'id',
            'compatibility_columns' => ['email'],
        ]);
        $this->policies()->registerGlobalMorph('test', [
            'table' => 'graph_missing_optional_morphs',
            'morph' => 'actor',
            'alias' => 'actor',
            'target_table' => 'graph_global_actors',
            'target_key' => 'id',
            'compatibility_columns' => ['email'],
        ], optional: true);

        $node = $this->archiveNode('graph_audit_logs');

        $this->assertCount(1, $node->globalMorphs);
        $this->assertSame('graph_global_actors', $node->globalMorphs[0]->targetTable);

        // Conflicting alias target across config and registrar fails.
        $this->createTable('graph_other_actors', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });
        $this->policies()->registerGlobal('test', 'graph_other_actors');
        $this->createOwnedTable('graph_second_audit_logs', function (Blueprint $table): void {
            $table->uuidMorphs('actor');
        });
        config()->set('tenancy.schema.global_morphs', [[
            'table' => 'graph_second_audit_logs',
            'morph' => 'actor',
            'alias' => 'actor',
            'target_table' => 'graph_other_actors',
            'target_key' => 'id',
        ]]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('global morph alias [actor] maps to conflicting targets (declared by [config] and [test]).');

        $this->graph()->archiveTables();
    }

    /**
     * Assert framework infrastructure tables default to global while users stays unclassified.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testFrameworkTablesDefaultToGlobalWhileUsersStaysUnclassified(): void
    {
        $this->assertSame([], config('tenancy.schema.global_tables'));
        $minimalDefaults = (new FrameworkGlobalTables(new ConfigRepository([])))->tables();
        $this->assertArrayHasKey('jobs', $minimalDefaults);
        $this->assertArrayNotHasKey('users', $minimalDefaults);

        foreach ([
            'cache',
            'cache_locks',
            'failed_jobs',
            'job_batch_deletions',
            'job_batch_results',
            'job_batches',
            'job_outbox',
            'jobs',
            'password_reset_tokens',
            'rate_limits',
            'sessions',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                $this->createTable($table, function (Blueprint $blueprint): void {
                    $blueprint->string('id')->primary();
                });
            }
        }

        $this->assertSame([], $this->graph()->unclassifiedTables());

        $this->createTable('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });

        $this->assertSame(['users'], $this->graph()->unclassifiedTables());
    }

    /**
     * Assert configured SQL framework tables on the default connection are treated as global,
     * while tables on other connections or non-SQL drivers remain unclassified.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testConfiguredFrameworkSqlTablesOnDefaultConnectionAreGlobal(): void
    {
        config()->set([
            'database.migrations.table' => 'custom_migrations',
            'queue.connections.custom_db' => [
                'driver' => 'database',
                'connection' => null,
                'table' => 'custom_jobs',
            ],
            'queue.connections.other_db' => [
                'driver' => 'database',
                'connection' => 'other',
                'table' => 'other_db_jobs',
            ],
            'queue.failed' => [
                'driver' => 'database-uuids',
                'database' => 'testing',
                'table' => 'custom_failed_jobs',
            ],
            'queue.batching' => [
                'driver' => 'redis',
                'database' => null,
                'table' => 'custom_job_batches',
                'results_table' => 'custom_job_batch_results',
                'deletions_table' => 'custom_job_batch_deletions',
            ],
            'queue.outbox' => [
                'databases' => ['testing'],
                'table' => 'custom_job_outbox',
            ],
            'cache.stores.custom_db' => [
                'driver' => 'database',
                'connection' => null,
                'table' => 'custom_cache',
                'lock_connection' => null,
                'lock_table' => 'custom_cache_locks',
            ],
            'cache.stores.split_locks' => [
                'driver' => 'database',
                'connection' => 'other',
                'table' => 'other_cache',
                'lock_connection' => 'testing',
                'lock_table' => 'split_cache_locks',
            ],
            'cache.stores.swoole' => [
                'driver' => 'swoole',
                'table' => 'swoole_memory_table',
            ],
            'session' => [
                'driver' => 'database',
                'connection' => null,
                'table' => 'custom_sessions',
            ],
            'auth.passwords.custom' => [
                'driver' => 'database',
                'connection' => 'testing',
                'table' => 'custom_password_resets',
            ],
            'auth.passwords.cache_broker' => [
                'driver' => 'cache',
                'table' => 'ignored_cache_broker_table',
            ],
            'rate-limiter.stores.custom_db' => [
                'driver' => 'database',
                'connection' => null,
                'table' => 'custom_rate_limits',
            ],
        ]);

        $expectedGlobal = [
            'custom_migrations',
            'custom_jobs',
            'custom_failed_jobs',
            'custom_job_batches',
            'custom_job_batch_results',
            'custom_job_batch_deletions',
            'custom_job_outbox',
            'custom_cache',
            'custom_cache_locks',
            'split_cache_locks',
            'custom_sessions',
            'custom_password_resets',
            'custom_rate_limits',
        ];
        $expectedUnclassified = [
            'ignored_cache_broker_table',
            'other_cache',
            'other_db_jobs',
            'swoole_memory_table',
        ];

        foreach ([...$expectedGlobal, ...$expectedUnclassified] as $table) {
            $this->createTable($table, function (Blueprint $blueprint): void {
                $blueprint->string('id')->primary();
            });
        }

        $this->assertSame($expectedUnclassified, $this->graph()->unclassifiedTables());
    }

    /**
     * Assert a weak framework default yields to direct tenant_id ownership while explicit global declarations still fail.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testWeakFrameworkDefaultYieldsToTenantOwnershipWhileExplicitGlobalFails(): void
    {
        $this->createOwnedTable('sessions');

        $tables = array_column($this->graph()->tables(), 'table');

        $this->assertContains('sessions', $tables);
        $this->assertSame([], $this->graph()->unclassifiedTables());

        config()->set('tenancy.schema.global_tables', ['sessions']);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('table [sessions] has tenant ownership but is also declared as a global table.');

        $this->graph()->tables();
    }

    /**
     * Assert unclassifiedTables returns empty when the tenant root table does not exist yet
     * and avoids column queries when no unclassified candidates exist.
     */
    public function testUnclassifiedTablesReturnsEmptyBeforeRootExistsAndSkipsColumnQueriesWhenAllGlobal(): void
    {
        $defaultConnection = config('database.default');
        $database = $this->app->make(DatabaseManager::class);
        $database->purge('graph_unmigrated');

        try {
            config()->set([
                'database.default' => 'graph_unmigrated',
                'database.connections.graph_unmigrated' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                    'foreign_key_constraints' => true,
                ],
                'tenancy.tenant_model' => Tenant::class,
                'tenancy.schema.global_tables' => [],
            ]);
            $connection = $database->connection('graph_unmigrated');
            $schema = $connection->getSchemaBuilder();
            $schema->create('orphan_table', function (Blueprint $table): void {
                $table->uuid('id')->primary();
            });

            $config = $this->app->make(Repository::class);
            $graph = new TenantTableGraph(
                $database,
                $config,
                new TenantTablePolicyRegistrar($config),
                $this->app,
                new FrameworkGlobalTables($config),
            );

            $this->assertSame([], $graph->unclassifiedTables());

            // Once tenants exists with only global tables, unclassifiedTables executes no PRAGMA column queries.
            $schema->drop('orphan_table');
            $schema->create('tenants', function (Blueprint $table): void {
                $table->uuid('id')->primary();
            });
            $schema->create('jobs', function (Blueprint $table): void {
                $table->id();
            });

            $queries = [];
            $connection->listen(static function (QueryExecuted $query) use (&$queries): void {
                $queries[] = $query->sql;
            });

            $this->assertSame([], $graph->unclassifiedTables());
            $baseQueryCount = count($queries);
            foreach ($queries as $sql) {
                $this->assertStringNotContainsString('table_xinfo', $sql);
                $this->assertStringNotContainsString('foreign_key_list', $sql);
            }

            // Even with a candidate table, unclassifiedTables inspects only candidate columns and never indexes or foreign keys.
            $schema->create('candidate_unclassified', function (Blueprint $table): void {
                $table->uuid('id')->primary();
            });
            $queries = [];

            $this->assertSame(['candidate_unclassified'], $graph->unclassifiedTables());
            $this->assertCount($baseQueryCount + 2, $queries);
            foreach ($queries as $sql) {
                $this->assertStringNotContainsString('foreign_key_list', $sql);
                $this->assertStringNotContainsString('"jobs"', $sql);
                $this->assertStringNotContainsString('"tenants"', $sql);
            }
        } finally {
            config()->set('database.default', $defaultConnection);
            $database->purge('graph_unmigrated');
        }
    }

    /**
     * Create a schema fixture table.
     */
    protected function createTable(string $name, Closure $callback): void
    {
        Schema::create($name, $callback);
    }

    /**
     * Create a directly tenant-owned schema fixture table.
     */
    protected function createOwnedTable(
        string $name,
        ?Closure $callback = null,
    ): void {
        $this->createTable(
            $name,
            static function (Blueprint $table) use ($callback): void {
                $table->uuid('id')->primary();
                $table->tenantUuid();

                if ($callback !== null) {
                    $callback($table);
                }
            },
        );
    }

    /**
     * Add a global table declaration.
     */
    protected function addGlobalTable(string $table): void
    {
        $tables = config()->array(
            'tenancy.schema.global_tables',
        );
        $tables[] = $table;
        config()->set(
            'tenancy.schema.global_tables',
            $tables,
        );
    }

    /**
     * Return one node from the validated ownership graph.
     */
    protected function node(string $table): TenantTableNode
    {
        return $this->findNode($this->graph()->tables(), $table);
    }

    /**
     * Return one node from the validated archive graph.
     */
    protected function archiveNode(string $table): TenantTableNode
    {
        return $this->findNode($this->graph()->archiveTables(), $table);
    }

    /**
     * Find one node in an already-derived graph.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function findNode(array $nodes, string $table): TenantTableNode
    {
        foreach ($nodes as $node) {
            if ($node->table === $table) {
                return $node;
            }
        }

        $this->fail("Graph node [{$table}] was not found.");
    }

    /**
     * Return deterministic graph facts for comparison.
     *
     * @param list<TenantTableNode> $nodes
     * @return array{tables: list<string>, deferred: array<string, list<list<string>>>}
     */
    protected function graphFacts(array $nodes): array
    {
        $deferred = [];

        foreach ($nodes as $node) {
            $deferred[$node->table] = $node->deferredReferences;
        }

        ksort($deferred);

        return [
            'tables' => array_column($nodes, 'table'),
            'deferred' => $deferred,
        ];
    }

    /**
     * Return the tenant table graph.
     */
    protected function graph(): TenantTableGraph
    {
        return $this->app->make(TenantTableGraph::class);
    }

    /**
     * Return a graph with reversed schema-introspection facts.
     */
    protected function reorderedGraph(): TenantTableGraph
    {
        return new ReorderedInspectionTenantTableGraph(
            $this->app->make(DatabaseManager::class),
            $this->app->make(Repository::class),
            $this->policies(),
            $this->app,
            $this->app->make(FrameworkGlobalTables::class),
        );
    }

    /**
     * Return the policy registrar.
     */
    protected function policies(): TenantTablePolicyRegistrar
    {
        return $this->app->make(TenantTablePolicyRegistrar::class);
    }
}

class GraphWrongTableModel extends Model
{
    protected ?string $table = 'graph_wrong_table';
}

class GraphWrongConnectionModel extends Model
{
    protected UnitEnum|string|null $connection = 'tenant-registry';

    protected ?string $table = 'graph_via_model_connection';
}

class GraphPrefixedTenant extends Tenant
{
    protected UnitEnum|string|null $connection = 'graph_prefixed';

    protected ?string $table = 'tenants';
}

class GraphUnversionedTransformer implements TenantTableTransformer
{
    /**
     * Return the archive projection version.
     */
    public function version(): string
    {
        return '';
    }

    /**
     * Transform a canonical source row for archive export.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function export(array $row): array
    {
        return $row;
    }

    /**
     * Transform an archive row for destination import.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function import(array $row): array
    {
        return $row;
    }

    /**
     * Return destination-owned fields excluded from equality.
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    public function destinationOwnedFields(array $row): array
    {
        return [];
    }

    /**
     * Assert that rebuilt destination-owned state is valid.
     *
     * @param array<string, mixed> $archiveRow
     * @param array<string, mixed> $destinationRow
     */
    public function ensureDestinationStateIsValid(array $archiveRow, array $destinationRow): void
    {
    }
}

class ReorderedInspectionTenantTableGraph extends TenantTableGraph
{
    /**
     * Inspect the schema with deliberately reversed fact ordering.
     */
    protected function inspect(
        Tenant $tenant,
        ConnectionInterface $connection,
        bool $forArchive = false,
    ): array {
        $inspection = parent::inspect($tenant, $connection, $forArchive);
        $inspection['nodes'] = array_reverse(
            $inspection['nodes'],
            preserve_keys: true,
        );
        $inspection['schemas'] = array_reverse(
            $inspection['schemas'],
            preserve_keys: true,
        );

        foreach ($inspection['schemas'] as &$schema) {
            $schema['foreign_keys'] = array_reverse(
                $schema['foreign_keys'],
            );
        }

        unset($schema);

        return $inspection;
    }
}
