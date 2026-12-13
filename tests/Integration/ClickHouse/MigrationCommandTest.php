<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Closure;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Exceptions\QueryException;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\ParallelTesting;
use Hypervel\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function strtolower;

class MigrationCommandTest extends TestCase
{
    /**
     * Provide a separate relational ledger without another external service.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('database.connections.migration_sqlite', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]);
    }

    #[DataProvider('ledgerConnections')]
    public function testMigrateRollbackRefreshAndFreshUseTheSelectedLedger(string $ledger): void
    {
        $this->withMigrationDatabase(function (Connection $connection) use ($ledger): void {
            $options = ['--database' => $ledger, '--path' => [__DIR__ . '/Fixtures/Migrations'], '--realpath' => true, '--force' => true];
            $this->artisan('migrate', [...$options, '--step' => true])->assertExitCode(0);
            $schema = $connection->getSchemaBuilder();
            $this->assertTrue($schema->hasTable('migration_events'));
            $this->assertSame('', $schema->describeColumns('migration_events')[1]->defaultKind);
            $this->assertSame(2, DB::connection($ledger)->table('migrations')->count());

            if ($ledger === 'migration_sqlite') {
                $this->assertFalse($schema->hasTable('migrations'));
            }

            $connection->table('migration_events')->insert(['id' => 1, 'label' => 'keep']);
            $this->artisan('migrate:rollback', [...$options, '--step' => 1])->assertExitCode(0);
            $this->assertSame('DEFAULT', $schema->describeColumns('migration_events')[1]->defaultKind);
            $this->assertSame(1, DB::connection($ledger)->table('migrations')->count());
            $this->assertSame(1, $connection->table('migration_events')->count());
            $this->artisan('migrate:refresh', $options)->assertExitCode(0);
            $this->assertSame(0, $connection->table('migration_events')->count());
            $this->assertSame(2, DB::connection($ledger)->table('migrations')->count());

            $connection->unprepared('CREATE TABLE stale_native (id UInt64) ENGINE = Memory');
            $connection->unprepared('CREATE VIEW stale_view AS SELECT id FROM stale_native');
            $this->artisan('migrate:fresh', [...$options, '--drop-views' => true])->assertExitCode(0);
            $this->assertFalse($schema->hasTable('stale_native'));
            $this->assertSame([], $schema->getViews($schema->getCurrentSchemaListing()));
            $this->assertTrue($schema->hasTable('migration_events'));
            $this->assertSame(2, DB::connection($ledger)->table('migrations')->count());
            $this->artisan('migrate:reset', $options)->assertExitCode(0);
            $this->assertFalse($schema->hasTable('migration_events'));
            $this->assertSame(0, DB::connection($ledger)->table('migrations')->count());
        });
    }

    /**
     * Run the same lifecycle with native and relational migration ledgers.
     */
    public static function ledgerConnections(): iterable
    {
        yield 'ClickHouse ledger' => ['migration_clickhouse'];
        yield 'SQLite ledger and ClickHouse DDL' => ['migration_sqlite'];
    }

    public function testPretendReadsChangeMetadataWithoutChangingTheTableOrLedger(): void
    {
        $this->withMigrationDatabase(function (Connection $connection): void {
            $options = ['--database' => 'migration_clickhouse', '--realpath' => true, '--force' => true];
            $this->artisan('migrate', [...$options, '--path' => [__DIR__ . '/Fixtures/Migrations/2026_09_10_000001_create_migration_events.php']])->assertExitCode(0);
            $connection->enableQueryLog();
            $this->artisan('migrate', [...$options, '--path' => [__DIR__ . '/Fixtures/Migrations'], '--pretend' => true])->assertExitCode(0);
            $queries = array_column($connection->getQueryLog(), 'query');
            $connection->disableQueryLog();
            $this->assertContains('describe table `migration_events`', $queries);
            $this->assertSame('DEFAULT', $connection->getSchemaBuilder()->describeColumns('migration_events')[1]->defaultKind);
            $this->assertSame(1, $connection->table('migrations')->count());
            $this->artisan('migrate', [...$options, '--path' => [__DIR__ . '/Fixtures/Migrations']])->assertExitCode(0);
            $this->assertSame('', $connection->getSchemaBuilder()->describeColumns('migration_events')[1]->defaultKind);
        });
    }

    public function testSchemaDumpFeedsNativeMigrationLoading(): void
    {
        $this->withMigrationDatabase(function (Connection $connection): void {
            $files = new Filesystem;
            $directory = ParallelTesting::tempDir('ClickHouseMigrationCommandTest');
            $files->deleteDirectory($directory);
            $files->makeDirectory($directory, 0755, true);
            $path = $directory . '/schema.sql';
            $options = ['--database' => 'migration_clickhouse', '--path' => [__DIR__ . '/Fixtures/Migrations'], '--realpath' => true, '--force' => true];

            try {
                $this->artisan('migrate', $options)->assertExitCode(0);
                $this->artisan('schema:dump', ['--database' => 'migration_clickhouse', '--path' => $path])->assertExitCode(0);
                $this->assertStringContainsString('2026_09_10_000002_change_migration_label', $files->get($path));
                $this->artisan('db:wipe', ['--database' => 'migration_clickhouse', '--force' => true])->assertExitCode(0);
                $this->assertFalse($connection->getSchemaBuilder()->hasTable('migrations'));
                $this->artisan('migrate', [...$options, '--schema-path' => $path])->assertExitCode(0);
                $this->assertTrue($connection->getSchemaBuilder()->hasTable('migration_events'));
                $this->assertSame(2, $connection->table('migrations')->count());
                $this->assertSame('', $connection->getSchemaBuilder()->describeColumns('migration_events')[1]->defaultKind);
                $this->artisan('schema:dump', ['--database' => 'migration_clickhouse', '--path' => $path, '--without-migration-data' => true])->assertExitCode(0);
                $this->assertStringNotContainsString('2026_09_10_000002_change_migration_label', $files->get($path));
                $this->assertStringContainsString('.migrations', $files->get($path));
            } finally {
                $files->deleteDirectory($directory);
            }
        });
    }

    public function testMigrateDoesNotProvisionAMissingDatabase(): void
    {
        $database = 'missing_migration_' . strtolower(Str::random(20));
        config(['database.connections.migration_clickhouse' => [...config()->array('database.connections.clickhouse'), 'database' => $database]]);

        try {
            $this->artisan('migrate', [
                '--database' => 'migration_clickhouse',
                '--path' => [__DIR__ . '/Fixtures/Migrations'],
                '--realpath' => true,
                '--force' => true,
            ])->run();

            $this->fail('Migrations must surface the missing database error.');
        } catch (QueryException $exception) {
            $this->assertSame(81, $exception->getCode());
            $this->assertStringContainsString('UNKNOWN_DATABASE', $exception->getMessage());
            $this->assertSame(0, ClickHouse::connection()->table('system.databases')->where('name', $database)->count());
        } finally {
            DB::purge('migration_clickhouse');
        }
    }

    /**
     * Give destructive command tests their own database instead of the shared worker schema.
     *
     * @param Closure(Connection): void $callback
     */
    protected function withMigrationDatabase(Closure $callback): void
    {
        $bootstrap = ClickHouse::connection();
        $database = 'migration_' . strtolower(Str::random(20));
        $bootstrap->getSchemaBuilder()->createDatabase($database);
        config(['database.connections.migration_clickhouse' => [...config()->array('database.connections.clickhouse'), 'database' => $database]]);

        try {
            $callback(ClickHouse::connection('migration_clickhouse'));
        } finally {
            DB::purge('migration_clickhouse');
            $bootstrap->getSchemaBuilder()->dropDatabaseIfExists($database);
        }
    }
}
