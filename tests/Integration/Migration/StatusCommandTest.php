<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Migration;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;

use function copy;

#[WithConfig('database.default', 'sqlite')]
#[WithConfig('database.connections.sqlite.database', ':memory:')]
class StatusCommandTest extends TestCase
{
    /**
     * Create the migration repository inside the test coroutine.
     */
    protected function setUpInCoroutine(): void
    {
        $this->app->make('migrator')->getRepository()->createRepository();
    }

    public function testMigrationsThatShouldNotRunAreReportedAsSkipped(): void
    {
        $this->app->make('migrator')->run([__DIR__ . '/../../Database/Fixtures/Migrator']);

        $this->artisan('migrate:status', ['--path' => __DIR__ . '/../../Database/Fixtures/Migrator', '--realpath' => true])
            ->assertOutputContains('Skipped')
            ->assertOutputMissing('Pending')
            ->assertSuccessful();
    }

    public function testMigrationDiscoveryKeepsTheApplicationRootLiteral(): void
    {
        $base = $this->app->basePath();
        $database = $this->app->databasePath();
        $root = ParallelTesting::tempDir('MigrationStatusPaths');
        $project = $root . '/project [a]';
        $migration = '2024_01_01_000000_create_airlines_table.php';
        $files = new Filesystem;
        $files->deleteDirectory($root);

        try {
            mkdir($project . '/modules/flight', recursive: true);
            mkdir($root . '/project a/database/migrations', recursive: true);
            copy(__DIR__ . '/Fixtures/status/' . $migration, $project . '/modules/flight/' . $migration);
            copy(__DIR__ . '/Fixtures/status/' . $migration, $root . '/project a/database/migrations/' . $migration);

            $this->app->setBasePath($project)->useDatabasePath($project . '/database');
            $this->artisan('migrate:status')->assertOutputContains('No migrations found')->assertSuccessful();

            foreach (['modules/*', 'modules/flight/' . $migration] as $path) {
                $this->artisan('migrate:status', ['--path' => [$path]])
                    ->assertOutputContains('2024_01_01_000000_create_airlines_table')
                    ->assertSuccessful();
            }
        } finally {
            $this->app->setBasePath($base)->useDatabasePath($database);
            $files->deleteDirectory($root);
        }
    }

    public function testSkippedMigrationsAreNotConsideredPending(): void
    {
        $this->app->make('migrator')->run([__DIR__ . '/../../Database/Fixtures/Migrator']);

        $this->artisan('migrate:status', ['--path' => __DIR__ . '/../../Database/Fixtures/Migrator', '--realpath' => true, '--pending' => 100])
            ->assertOutputContains('No pending migrations')
            ->assertSuccessful();
    }

    public function testShouldRunIsNotEvaluatedAfterThePendingMigrationsItMayDependOn(): void
    {
        $this->artisan('migrate:status', ['--path' => __DIR__ . '/Fixtures/status', '--realpath' => true, '--pending' => 100])
            ->assertOutputMissing('2024_01_01_000000_create_airlines_table')
            ->assertOutputContains('2024_01_02_000000_create_flights_table')
            ->assertOutputContains('2024_01_03_000000_add_name_to_flights_table')
            ->assertExitCode(100);

        $this->app->make('migrator')->run([__DIR__ . '/Fixtures/status']);

        $this->assertFalse(Schema::hasTable('airlines'));
        $this->assertTrue(Schema::hasColumn('flights', 'name'));
    }

    public function testABarePendingOptionFiltersTheListWithoutChangingTheExitCode(): void
    {
        $this->artisan('migrate:status', ['--path' => __DIR__ . '/Fixtures/status', '--realpath' => true, '--pending' => null])
            ->assertOutputMissing('2024_01_01_000000_create_airlines_table')
            ->assertOutputContains('2024_01_02_000000_create_flights_table')
            ->assertSuccessful();
    }
}
