<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Database;

use Closure;
use Hypervel\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\CreateTenant;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\Export\TenantExporter;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Database\Import\TenantImportCursor;
use Hypervel\Tenancy\Database\Import\TenantImporter;
use Hypervel\Tenancy\Enums\TenantImportStage;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Tenancy\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function array_column;
use function bin2hex;
use function in_array;
use function random_bytes;
use function str_contains;
use function str_starts_with;
use function strtolower;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql'])]
class TenantArchiveAutoIncrementDatabaseTest extends TestCase
{
    use DatabaseTruncation;

    private string $tempDir;

    /**
     * Configure local export storage and non-Redis tenant cache defaults.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $this->tempDir = ParallelTesting::tempDir('TenantArchiveAutoIncrement');
        $app->make(Repository::class)->set([
            'filesystems.disks.tenancy-export' => [
                'driver' => 'local',
                'root' => $this->tempDir,
            ],
            'queue.connections.tenancy-test' => [
                'driver' => 'redis',
                'retry_after' => 3900,
            ],
            'cache.stores.tenant' => [
                'driver' => 'tenant',
                'store' => 'array',
            ],
            'tenancy.data_operations.connection' => 'tenancy-test',
            'tenancy.data_operations.queue' => 'tenancy-data',
            'tenancy.export.disk' => 'tenancy-export',
            'tenancy.redis.purge_connections' => [],
            'tenancy.domains.platform_domains' => [],
        ]);
    }

    /**
     * Remove exported archive files.
     */
    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function testNonUniqueAutoIncrementColumnRoundTripsThroughExportImportAndReplay(): void
    {
        $tableName = 'archive_sequence_rows';

        try {
            $this->createAutoIncrementTable($tableName, static function (Blueprint $table): void {
                $table->timestamps(6);
                $table->timeTz('opens_at', 6)->nullable();
                $table->dateTime('starts_at', 6)->nullable();
            });

            $tenant = $this->createArchivedTenant();
            $other = $this->createArchivedTenant();
            $firstId = (string) Str::uuid7();
            $secondId = (string) Str::uuid7();
            $otherId = (string) Str::uuid7();

            DB::table($tableName)->insert([
                'id' => $firstId,
                'tenant_id' => $tenant->getTenantKey(),
                'code' => 'first',
            ]);
            DB::table($tableName)->insert([
                'id' => $otherId,
                'tenant_id' => $other->getTenantKey(),
                'code' => 'other',
            ]);
            DB::table($tableName)->insert([
                'id' => $secondId,
                'tenant_id' => $tenant->getTenantKey(),
                'code' => 'second',
            ]);

            $expected = DB::table($tableName)
                ->where('tenant_id', $tenant->getTenantKey())
                ->orderBy('sequence')
                ->pluck('sequence', 'id')
                ->map(static fn (mixed $value): int => (int) $value)
                ->all();

            $this->assertCount(2, $expected);
            $this->assertGreaterThan(0, $expected[$firstId]);
            $this->assertGreaterThan($expected[$firstId], $expected[$secondId]);

            $path = TenantArchivePath::from('archive-auto-increment/round-trip');
            $reads = 0;
            $from = 'from ' . DB::connection()->getQueryGrammar()->wrapTable($tableName);
            DB::listen(static function (QueryExecuted $query) use ($from, &$reads): void {
                if (str_starts_with($query->sql, 'select ') && str_contains($query->sql, $from)) {
                    ++$reads;
                }
            });
            $manifest = $this->exportTenant($tenant, $path);
            $this->assertSame(1, $reads, 'A narrow table fits in one read without a sizing query.');

            DB::table($tableName)->where('tenant_id', $tenant->getTenantKey())->delete();
            DB::table('tenants')->where('id', $tenant->getTenantKey())->delete();

            $this->importTenantWithInsertReplay($manifest, $path);

            $restored = DB::table($tableName)
                ->where('tenant_id', $tenant->getTenantKey())
                ->orderBy('sequence')
                ->pluck('sequence', 'id')
                ->map(static fn (mixed $value): int => (int) $value)
                ->all();

            $this->assertSame($expected, $restored);
        } finally {
            Schema::dropIfExists($tableName);
        }
    }

    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testCompositeUniqueAutoIncrementColumnIsRejected(): void
    {
        $tableName = 'archive_composite_unique_inc_rows';

        try {
            $this->createAutoIncrementTable(
                $tableName,
                static function (Blueprint $table): void {
                    $table->unique(['tenant_id', 'sequence']);
                },
            );

            $this->expectException(MisconfigurationException::class);
            $this->expectExceptionMessage(
                "auto-increment column [{$tableName}.sequence] in a primary or unique index",
            );

            $this->app->make(TenantTableGraph::class)->archiveTables();
        } finally {
            Schema::dropIfExists($tableName);
        }
    }

    #[RequiresDatabase('pgsql')]
    #[DataProvider('postgresUniqueAutoIncrementLayouts')]
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testPostgresUniqueAutoIncrementLayoutsAreRejected(string $indexSql): void
    {
        $tableName = 'archive_pg_unique_inc_rows';

        try {
            $this->createAutoIncrementTable(
                $tableName,
                static function (Blueprint $table): void {
                    $table->boolean('active')->default(true);
                },
            );
            DB::statement($indexSql);

            $this->expectException(MisconfigurationException::class);
            $this->expectExceptionMessage(
                "auto-increment column [{$tableName}.sequence] in a primary or unique index",
            );

            $this->app->make(TenantTableGraph::class)->archiveTables();
        } finally {
            Schema::dropIfExists($tableName);
        }
    }

    /**
     * Provide PostgreSQL-only unique index layouts covering an auto-increment column.
     *
     * @return iterable<string, array{string}>
     */
    public static function postgresUniqueAutoIncrementLayouts(): iterable
    {
        yield 'partial unique index' => [
            'create unique index archive_pg_partial_seq_idx on archive_pg_unique_inc_rows (sequence) where active',
        ];

        yield 'mixed expression and column unique index' => [
            'create unique index archive_pg_expr_seq_idx on archive_pg_unique_inc_rows (lower(code), sequence)',
        ];
    }

    #[RequiresDatabase('pgsql')]
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testPostgresIdentityColumnsOnPrefixedConnection(): void
    {
        $config = $this->app->make(Repository::class);
        $defaultConnection = $config->string('database.default');
        $schemaName = 'tenancy_prefixed_' . bin2hex(random_bytes(5));
        $prefixedConnection = 'pgsql_prefixed_identity';
        $prefix = 'tenancy_id_';

        DB::statement("create schema \"{$schemaName}\"");

        try {
            $base = (new ConfigurationUrlParser)->parseConfiguration(
                $config->array("database.connections.{$defaultConnection}"),
            );
            $config->set("database.connections.{$prefixedConnection}", [
                ...$base,
                'prefix' => $prefix,
                'search_path' => $schemaName,
            ]);
            $config->set('database.default', $prefixedConnection);
            $this->artisan('migrate', [
                '--database' => $prefixedConnection,
                '--force' => true,
            ])->assertSuccessful();

            $connection = DB::connection($prefixedConnection);
            $connection->statement(
                "create table \"{$schemaName}\".\"{$prefix}identity_by_default\" (id uuid primary key, tenant_id uuid not null references \"{$schemaName}\".\"{$prefix}tenants\" (id), sequence bigint generated by default as identity not null)",
            );
            $connection->statement(
                "create index {$prefix}identity_by_default_tenant_idx on \"{$schemaName}\".\"{$prefix}identity_by_default\" (tenant_id)",
            );

            $tables = array_column(
                $this->app->make(TenantTableGraph::class)->archiveTables(),
                'table',
            );
            $this->assertContains('identity_by_default', $tables);

            $connection->statement(
                "create table \"{$schemaName}\".\"{$prefix}identity_always\" (id uuid primary key, tenant_id uuid not null references \"{$schemaName}\".\"{$prefix}tenants\" (id), sequence bigint generated always as identity not null)",
            );
            $connection->statement(
                "create index {$prefix}identity_always_tenant_idx on \"{$schemaName}\".\"{$prefix}identity_always\" (tenant_id)",
            );

            $this->expectException(MisconfigurationException::class);
            $this->expectExceptionMessage(
                'generated-always identity column [identity_always.sequence]',
            );

            $this->app->make(TenantTableGraph::class)->archiveTables();
        } finally {
            $config->set('database.default', $defaultConnection);
            DB::purge($prefixedConnection);
            DB::statement("drop schema if exists \"{$schemaName}\" cascade");
        }
    }

    /**
     * Create a UUID-keyed tenant-owned table with a non-unique auto-increment sequence column.
     *
     * @param null|Closure(Blueprint): void $extend
     */
    private function createAutoIncrementTable(string $tableName, ?Closure $extend = null): void
    {
        $driver = DB::connection()->getDriverName();

        Schema::create($tableName, static function (Blueprint $table) use ($driver, $extend): void {
            $table->uuid('id')->primary();
            $table->tenantUuid();
            $table->string('code');

            $sequence = $table->unsignedBigInteger('sequence');

            if ($driver === 'pgsql') {
                $sequence->autoIncrement();
            } else {
                $table->index('sequence');
            }

            $extend?->__invoke($table);
        });

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            Schema::table($tableName, static function (Blueprint $table): void {
                $table->unsignedBigInteger('sequence')->autoIncrement()->change();
            });
        }
    }

    /**
     * Create one archived tenant fixture.
     */
    private function createArchivedTenant(): Tenant
    {
        /** @var Tenant $tenant */
        $tenant = $this->app->make(CreateTenant::class)->handle([
            'name' => 'Acme',
            'slug' => strtolower((string) Str::uuid7()),
        ]);
        $now = CarbonImmutable::now('UTC');
        DB::table('tenants')
            ->where('id', $tenant->getTenantKey())
            ->update([
                'status' => TenantStatus::Archived->value,
                'archived_at' => $now,
                'purge_eligible_at' => $now->addDay(),
            ]);

        return Tenant::query()->findOrFail($tenant->getTenantKey());
    }

    /**
     * Export a tenant archive across bounded deliveries.
     */
    private function exportTenant(Tenant $tenant, TenantArchivePath $path): TenantArchiveManifest
    {
        $operationUuid = (string) Str::uuid7();
        $asOf = CarbonImmutable::now('UTC');
        $candidate = null;
        $deliveries = 0;

        do {
            $result = $this->app->make(TenantExporter::class)->export(
                tenantKey: $tenant->getTenantKey(),
                operationUuid: $operationUuid,
                diskName: 'tenancy-export',
                path: $path,
                asOf: $asOf,
                candidate: $candidate,
                initial: $deliveries === 0,
            );
            $candidate = $result->manifest;
            $this->assertLessThan(100, ++$deliveries);
        } while (! $result->completed);

        $this->assertNotNull($result->manifest);

        return $result->manifest;
    }

    /**
     * Import a tenant archive, replaying the insert delivery once to verify idempotency.
     */
    private function importTenantWithInsertReplay(
        TenantArchiveManifest $manifest,
        TenantArchivePath $path,
    ): void {
        $importer = $this->app->make(TenantImporter::class);
        $operationUuid = (string) Str::uuid7();
        $cursor = new TenantImportCursor;
        $replayedInsert = false;
        $deliveries = 0;

        do {
            $insertCursor = $cursor->stage === TenantImportStage::Insert ? $cursor : null;
            $result = $importer->import(
                tenantKey: $manifest->tenantKey,
                operationUuid: $operationUuid,
                manifestHash: $manifest->hash(),
                diskName: 'tenancy-export',
                path: $path,
                cursor: $cursor,
            );

            if ($insertCursor !== null && ! $replayedInsert) {
                $replayedInsert = true;
                $replay = $importer->import(
                    tenantKey: $manifest->tenantKey,
                    operationUuid: $operationUuid,
                    manifestHash: $manifest->hash(),
                    diskName: 'tenancy-export',
                    path: $path,
                    cursor: $insertCursor,
                );
                $this->assertEquals($result, $replay);
            }

            $cursor = $result->cursor;
            $this->assertLessThan(100, ++$deliveries);
        } while (! $result->completed);

        $this->assertTrue($replayedInsert);
    }
}
