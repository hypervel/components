<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Databases;

use Hypervel\Database\Events\DatabaseRefreshed;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Foundation\Testing\RefreshDatabaseState;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use PDO;
use RuntimeException;

use function Hypervel\Testbench\workbench_path;

#[WithConfig('database.default', 'testing')]
#[WithConfig('database.connections.secondary', ['driver' => 'sqlite', 'database' => ':memory:'])]
class FreshDatabaseCleanupTest extends TestCase
{
    use DatabaseMigrations;

    private string $path;

    private string $migrationConnection = 'secondary';

    private PDO $refreshed;

    private PDO $untouched;

    /**
     * Run the trait explicitly after selecting each test's migration path.
     */
    protected function setUpDatabaseTraits(array $uses): void
    {
    }

    /**
     * Check the original databases after the real teardown callbacks have run.
     */
    protected function tearDown(): void
    {
        parent::tearDown();

        if (isset($this->refreshed)) {
            $this->assertSame([], $this->refreshed->query("select name from sqlite_master where name not like 'sqlite_%'")->fetchAll());
            $this->assertFalse(RefreshDatabaseState::$parallelDatabaseMigrated);
        }

        if (isset($this->untouched)) {
            $this->assertSame(1, $this->untouched->query("select count(*) from sqlite_master where name = 'untouched'")->fetchColumn());
        }
    }

    /**
     * Migrate a custom path on a separate connection.
     */
    protected function migrateFreshUsing(): array
    {
        return [
            '--database' => $this->migrationConnection,
            '--path' => [$this->path],
            '--realpath' => true,
            '--drop-views' => true,
        ];
    }

    public function testCleanupDropsTheWholeRefreshedSchemaAndLeavesTheDefaultAlone(): void
    {
        $this->path = workbench_path('database/migrations');
        DB::statement('create table untouched (id integer)');
        $this->untouched = DB::connection()->getPdo();
        $this->runDatabaseMigrations();
        RefreshDatabaseState::$parallelDatabaseMigrated = true;
        $this->refreshed = DB::connection('secondary')->getPdo();
        $this->assertTrue(DB::connection('secondary')->getSchemaBuilder()->hasTable('testbench_users'));
        $this->refreshed->exec('create table extra (id integer)');
        $this->refreshed->exec('create view extra_view as select * from extra');
        DB::connection('secondary')->beginTransaction();
    }

    #[WithConfig('database.connections.secondary.database', 'file:cleanup_options?mode=memory&cache=shared')]
    public function testCleanupAllowsAConnectionOptionChangeOnTheSameDatabase(): void
    {
        $this->path = workbench_path('database/migrations');
        config(['database.connections.secondary.url' => 'sqlite://null?read[host]=reader&write[0][host]=first&write[1][host]=second']);
        $this->runDatabaseMigrations();
        $this->refreshed = DB::connection('secondary')->getPdo();
        $writer = DB::connection('secondary')->getConfig('host') === 'first' ? 'second' : 'first';

        DB::purge('secondary');
        config([
            'database.connections.secondary.foreign_key_constraints' => true,
            'database.connections.secondary.url' => "sqlite://null?read[host]=reader&write[host]={$writer}",
        ]);
        $this->assertSame($writer, DB::connection('secondary')->getConfig('host'));
        $this->assertTrue(DB::connection('secondary')->getSchemaBuilder()->hasTable('testbench_users'));
    }

    public function testCleanupUsesTheViewOptionFromEachRefresh(): void
    {
        $this->path = workbench_path('database/migrations');
        $this->app->make('events')->listen(DatabaseRefreshed::class, function (DatabaseRefreshed $event): void {
            if ($event->database === 'secondary') {
                $this->realArtisan('migrate:fresh', ['--database' => 'testing']);
            }
        });

        $this->runDatabaseMigrations();
        $this->refreshed = DB::connection('secondary')->getPdo();
        $this->refreshed->exec('create view drop_me as select 1');
        $default = DB::connection()->getPdo();
        $default->exec('create view keep_me as select 1');

        $this->reloadApplication();

        $this->assertSame(1, $default->query('select * from keep_me')->fetchColumn());
    }

    public function testCleanupRefusesAReplacementDatabaseAndStillCleansTheOtherTarget(): void
    {
        $this->migrationConnection = 'testing';
        $this->path = __DIR__ . '/../Fixtures/database/secondary-migrations';
        $this->runDatabaseMigrations();
        $this->assertTrue(DB::connection('secondary')->getSchemaBuilder()->hasTable('secondary_records'));
        $this->refreshed = DB::connection('testing')->getPdo();
        $this->refreshed->exec('create table extra (id integer)');

        DB::purge('secondary');
        config(['database.connections.secondary.database' => 'file:replacement?mode=memory']);
        $this->untouched = DB::connection('secondary')->getPdo();
        $this->untouched->exec('create table untouched (id integer)');

        try {
            $this->reloadApplication();
            $this->fail('Expected teardown to refuse the replacement database.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Refusing to wipe the replacement database on connection [secondary].', $exception->getMessage());
        }
    }

    public function testCleanupAlsoRunsAfterPartialMigrationFailure(): void
    {
        $this->path = __DIR__ . '/Fixtures/failed-migration';

        try {
            $this->runDatabaseMigrations();
            $this->fail('The incomplete migration must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Incomplete migration.', $exception->getMessage());
        }

        $this->refreshed = DB::connection('secondary')->getPdo();
        $this->assertTrue(DB::connection('secondary')->getSchemaBuilder()->hasTable('partial_work'));
    }
}
