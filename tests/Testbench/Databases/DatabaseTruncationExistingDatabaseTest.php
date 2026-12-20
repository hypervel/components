<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Databases;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Foundation\Testing\RefreshDatabaseState;
use Hypervel\Support\Facades\ParallelTesting;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Concerns\WithHypervelMigrations;
use Hypervel\Testbench\TestCase;
use Override;
use PHPUnit\Framework\Attributes\Test;

use function Hypervel\Testbench\workbench_path;

class DatabaseTruncationExistingDatabaseTest extends TestCase
{
    use DatabaseTruncation;
    use WithHypervelMigrations;

    private static string $databaseDirectory;

    /**
     * Start with a migrated database from a previous test class.
     */
    #[Override]
    public static function setUpBeforeClass(): void
    {
        RefreshDatabaseState::$migrated = true;

        parent::setUpBeforeClass();

        // Set this after the class reset to check that truncation clears it.
        RefreshDatabaseState::$migratedParallelDatabase = ['testing', 'previous_test_1'];
    }

    #[Override]
    protected function defineEnvironment(ApplicationContract $app): void
    {
        self::$databaseDirectory = ParallelTesting::tempDir('database-truncation-existing');

        $files = new Filesystem;
        $files->ensureDirectoryExists(self::$databaseDirectory);
        $files->put(self::$databaseDirectory . '/database.sqlite', '');

        $app->make('config')->set(
            'database.connections.testing.database',
            self::$databaseDirectory . '/database.sqlite',
        );
    }

    #[Override]
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(workbench_path('database/migrations'));
    }

    #[Test]
    public function itRunsNewMigrationPathsWhenThePersistentDatabaseWasAlreadyMigrated(): void
    {
        $this->assertSame([], $this->cachedTestMigratorProcessors);
        $this->assertNull(RefreshDatabaseState::$migratedParallelDatabase);
        $this->assertTrue(Schema::hasTable('users'));
        $this->assertTrue(Schema::hasTable('testbench_users'));
    }

    #[Override]
    protected function tearDown(): void
    {
        try {
            parent::tearDown();

            $this->assertTrue(RefreshDatabaseState::$migrated);
        } finally {
            (new Filesystem)->deleteDirectory(self::$databaseDirectory);
        }
    }
}
