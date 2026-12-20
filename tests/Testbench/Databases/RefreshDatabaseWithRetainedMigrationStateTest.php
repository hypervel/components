<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Databases;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Foundation\Testing\RefreshDatabaseState;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\Define;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Attributes\WithEnv;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Testbench\Concerns\WithHypervelMigrations;
use Hypervel\Testbench\Foundation\Env;
use Hypervel\Testbench\TestCase;
use Override;
use PDO;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Test;

use function Hypervel\Testbench\default_migration_path;
use function Hypervel\Testbench\workbench_path;

#[WithConfig('database.default', 'testing')]
class RefreshDatabaseWithRetainedMigrationStateTest extends TestCase
{
    use RefreshDatabase;
    use WithHypervelMigrations;

    /**
     * Retain migration state from a persistent database class.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // Persistent database classes retain this flag without an in-memory PDO.
        RefreshDatabaseState::$migrated = true;
        RefreshDatabaseState::$parallelDatabaseMigrated = true;
        RefreshDatabaseState::$inMemoryConnections = [];
    }

    /**
     * Load package migrations alongside the framework migrations.
     */
    #[Override]
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(workbench_path('database/migrations'));

        if (Env::get('TESTBENCH_NOTIFICATIONS')) {
            $this->loadMigrationsFrom(default_migration_path('notifications'));
        }
    }

    /**
     * Reuse a fixed primary key to detect seeds that survive a test rollback.
     */
    #[Override]
    protected function defineDatabaseSeeders(): void
    {
        DB::table('testbench_users')->insert(['id' => 42, 'email' => 'seed@example.org', 'password' => 'secret']);
    }

    #[Test]
    public function itMigratesDefaultAndPackageTablesDespiteRetainedPersistentState(): PDO
    {
        $this->assertFalse(RefreshDatabaseState::$parallelDatabaseMigrated);
        $this->assertTrue(Schema::hasTable('users'));
        $this->assertTrue(Schema::hasTable('testbench_users'));
        DB::table('users')->insert(['name' => 'Alice', 'email' => 'alice@example.org', 'password' => 'secret']);

        return DB::connection()->getPdo();
    }

    #[Test]
    #[Depends('itMigratesDefaultAndPackageTablesDespiteRetainedPersistentState')]
    public function itReusesTheMigratedSchemaWithoutKeepingWrites(PDO $database): void
    {
        $this->assertSame($database, DB::connection()->getPdo());
        $this->assertSame('seed@example.org', DB::table('testbench_users')->where('id', 42)->value('email'));
        $this->assertSame(0, DB::table('users')->count());
        $this->assertFalse(Schema::hasTable('notifications'));
    }

    #[Test]
    #[WithConfig('database.connections.testing.pool.testing_enabled', true)]
    #[Depends('itReusesTheMigratedSchemaWithoutKeepingWrites')]
    public function itRestartsTheTransactionAndSeedsTheReloadedApplication(): void
    {
        $original = DB::connection();
        $original->table('testbench_users')->where('id', 42)->delete();

        $this->reloadApplication();

        $this->assertNotSame($original, DB::connection());
        $this->assertSame(1, DB::transactionLevel());
        $this->assertSame('seed@example.org', DB::table('testbench_users')->where('id', 42)->value('email'));
    }

    #[Test]
    #[Depends('itReusesTheMigratedSchemaWithoutKeepingWrites')]
    #[WithMigration('notifications')]
    public function itAddsMethodSpecificMigrations(): void
    {
        $this->assertTrue(Schema::hasTable('notifications'));
        $this->assertTrue(Schema::hasTable('testbench_users'));
    }

    #[Test]
    #[Depends('itAddsMethodSpecificMigrations')]
    public function itRestoresTheClassSchema(): void
    {
        $this->assertFalse(Schema::hasTable('notifications'));
        $this->assertTrue(Schema::hasTable('testbench_users'));
    }

    #[Test]
    #[Depends('itRestoresTheClassSchema')]
    #[WithEnv('TESTBENCH_NOTIFICATIONS', '1')]
    public function itMigratesUsingMethodEnvironmentVariables(): void
    {
        $this->assertTrue(Schema::hasTable('notifications'));
    }

    #[Test]
    #[Depends('itMigratesUsingMethodEnvironmentVariables')]
    public function itRestoresTheClassSchemaAfterMethodEnvironmentVariables(): void
    {
        $this->assertFalse(Schema::hasTable('notifications'));
        $this->assertTrue(Schema::hasTable('users'));
    }

    #[Test]
    #[Depends('itRestoresTheClassSchemaAfterMethodEnvironmentVariables')]
    #[Define('env', static function (Application $app): void {
        $app->make('config')->set('database.connections.testing.prefix', 'custom_');
    })]
    public function itIsolatesTheSchemaSelectedByAShorthandEnvironmentAttribute(): void
    {
        $this->assertSame('custom_', DB::connection()->getTablePrefix());
        $this->assertTrue(Schema::hasTable('users'));
        $this->assertFalse(Schema::hasTable('notifications'));
    }

    #[Test]
    #[Depends('itIsolatesTheSchemaSelectedByAShorthandEnvironmentAttribute')]
    public function itRestoresTheUnprefixedClassSchema(): void
    {
        $this->assertSame('', DB::connection()->getTablePrefix());
        $this->assertTrue(Schema::hasTable('users'));
    }
}
