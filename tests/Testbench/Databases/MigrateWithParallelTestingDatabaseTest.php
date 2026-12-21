<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Databases;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Seeder;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Testbench\Fixtures\InteractsWithParallelTestingEnvironment;
use Override;
use PHPUnit\Framework\Attributes\Test;

use function Hypervel\Testbench\workbench_path;
use function touch;

class MigrateWithParallelTestingDatabaseTest extends TestCase
{
    use InteractsWithParallelTestingEnvironment;

    #[Override]
    protected function setUp(): void
    {
        $this->setUpParallelTestingSqliteFile('MigrateWithParallelTestingDatabaseTest');

        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->tearDownParallelTestingSqliteFile();
        }
    }

    #[Override]
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set('database.connections.file', [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
        ]);
    }

    #[Override]
    protected function defineDatabaseMigrations(): void
    {
        // Already switched by an explicit call, which the automatic one must not switch again.
        $this->usesParallelTestingDatabase($this->app, 'file');

        $this->loadMigrationsFrom([
            '--database' => 'file',
            '--path' => workbench_path('database/migrations'),
        ]);
    }

    #[Test]
    public function itMigratesADatabaseForEachParallelTestingProcess(): void
    {
        $this->assertSame("{$this->databasePath}_test_9999", config('database.connections.file.database'));

        $this->assertSame('crynobone@gmail.com', DB::connection('file')->table('testbench_users')->value('email'));
    }

    #[Test]
    public function itLeavesTheOriginalDatabaseUntouched(): void
    {
        config(['database.connections.original' => [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
        ]]);

        $this->assertFalse(Schema::connection('original')->hasTable('testbench_users'));
    }

    #[Test]
    public function itAutomaticallyProvisionsAFreshPreSuffixedDefaultDatabase(): void
    {
        $defaultBasePath = $this->temporaryDirectory . '/default.sqlite';
        touch($defaultBasePath);
        $defaultWorkerPath = "{$defaultBasePath}_test_9999";

        config([
            'database.default' => 'default_file',
            'database.connections.default_file' => [
                'driver' => 'sqlite',
                'database' => $defaultWorkerPath,
                'prefix' => '',
            ],
            'database.connections.default_original' => [
                'driver' => 'sqlite',
                'database' => $defaultBasePath,
                'prefix' => '',
            ],
        ]);
        DB::purge('default_file');

        $this->loadMigrationsFrom(workbench_path('database/migrations'));

        $this->assertFileExists($defaultWorkerPath);
        $this->assertSame('crynobone@gmail.com', DB::connection('default_file')->table('testbench_users')->value('email'));
        $this->assertFalse(Schema::connection('default_original')->hasTable('testbench_users'));
    }

    #[Test]
    public function itIsolatesRoutedMigrationTargetWithoutDroppingExistingWorkerSchema(): void
    {
        $sharedBasePath = $this->temporaryDirectory . '/shared.sqlite';
        touch($sharedBasePath);
        $sharedWorkerPath = "{$sharedBasePath}_test_9999";
        touch($sharedWorkerPath);

        config([
            'database.default' => 'pooled_file',
            'database.connections.pooled_file' => [
                'driver' => 'sqlite',
                'database' => $sharedWorkerPath,
                'prefix' => '',
                'migrations_connection' => 'direct_file',
            ],
            'database.connections.direct_file' => [
                'driver' => 'sqlite',
                'database' => $sharedBasePath,
                'prefix' => '',
            ],
            'database.connections.shared_original' => [
                'driver' => 'sqlite',
                'database' => $sharedBasePath,
                'prefix' => '',
            ],
        ]);
        DB::purge('pooled_file');
        DB::purge('direct_file');

        Schema::connection('pooled_file')->create('existing_worker_items', static function (Blueprint $table): void {
            $table->id();
        });

        RoutedMigrationDatabaseSeeder::$connection = null;

        $this->loadMigrationsFrom([
            '--database' => 'pooled_file',
            '--path' => workbench_path('database/migrations'),
            '--seed' => true,
            '--seeder' => RoutedMigrationDatabaseSeeder::class,
        ]);

        $this->assertSame('pooled_file', RoutedMigrationDatabaseSeeder::$connection);
        $this->assertSame($sharedWorkerPath, config('database.connections.direct_file.database'));
        $this->assertSame($sharedWorkerPath, config('database.connections.pooled_file.database'));
        $this->assertTrue(Schema::connection('pooled_file')->hasTable('existing_worker_items'));
        $this->assertSame('crynobone@gmail.com', DB::connection('pooled_file')->table('testbench_users')->value('email'));
        $this->assertFalse(Schema::connection('shared_original')->hasTable('testbench_users'));
    }

    #[Test]
    public function itAlignsAndRollsBackScopedRoutedMigrationsOnTheResolvedConnection(): void
    {
        $globalWorkerPath = $this->temporaryDirectory . '/global.sqlite_test_9999';
        touch($globalWorkerPath);
        $scopedBasePath = $this->temporaryDirectory . '/scoped.sqlite';
        touch($scopedBasePath);
        $scopedWorkerPath = "{$scopedBasePath}_test_9999";

        config([
            'database.default' => 'global_default',
            'database.connections.global_default' => [
                'driver' => 'sqlite',
                'database' => $globalWorkerPath,
                'prefix' => '',
            ],
            'database.connections.pooled_file' => [
                'driver' => 'sqlite',
                'database' => $scopedBasePath,
                'prefix' => '',
                'migrations_connection' => 'direct_file',
            ],
            'database.connections.direct_file' => [
                'driver' => 'sqlite',
                'database' => $scopedBasePath,
                'prefix' => '',
            ],
            'database.connections.scoped_original' => [
                'driver' => 'sqlite',
                'database' => $scopedBasePath,
                'prefix' => '',
            ],
        ]);
        DB::purge('global_default');
        DB::purge('pooled_file');
        DB::purge('direct_file');

        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'global_default',
            '--path' => workbench_path('database/migrations'),
            '--realpath' => true,
        ]));

        DB::usingConnection('pooled_file', function (): void {
            $this->loadMigrationsFrom(workbench_path('database/migrations'));
        });

        $this->assertSame($scopedWorkerPath, config('database.connections.direct_file.database'));
        $this->assertSame($scopedWorkerPath, config('database.connections.pooled_file.database'));
        $this->assertSame('crynobone@gmail.com', DB::connection('pooled_file')->table('testbench_users')->value('email'));
        $this->assertFalse(Schema::connection('scoped_original')->hasTable('testbench_users'));

        $this->tearDownInteractsWithMigrations();

        $this->assertFalse(Schema::connection('pooled_file')->hasTable('testbench_users'));
        $this->assertTrue(Schema::connection('global_default')->hasTable('testbench_users'));
        $this->assertFalse(Schema::connection('scoped_original')->hasTable('testbench_users'));
    }
}

class RoutedMigrationDatabaseSeeder extends Seeder
{
    public static ?string $connection = null;

    /**
     * Record the default connection selected for seeding.
     */
    public function run(): void
    {
        self::$connection = DB::getDefaultConnection();
    }
}
