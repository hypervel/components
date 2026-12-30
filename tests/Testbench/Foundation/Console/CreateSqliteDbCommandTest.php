<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Foundation\Console;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Testbench\Concerns\Database\InteractsWithSqliteDatabaseFile;
use Hypervel\Testbench\TestbenchServiceProvider;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use Override;
use PHPUnit\Framework\Attributes\Test;

use function file_exists;
use function Hypervel\Filesystem\join_paths;

class CreateSqliteDbCommandTest extends TestCase
{
    use InteractsWithSqliteDatabaseFile;

    #[Override]
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [
            TestbenchServiceProvider::class,
        ];
    }

    #[Test]
    public function itCanGenerateDatabaseUsingCommand(): void
    {
        $this->withoutSqliteDatabase(function (): void {
            $this->assertFalse(file_exists(database_path('database.sqlite')));

            $this->artisan('package:create-sqlite-db')
                ->assertOutputContains('File [@hypervel/database/database.sqlite] generated')
                ->assertSuccessful();

            $this->assertTrue(file_exists(database_path('database.sqlite')));
        });
    }

    #[Test]
    public function itCannotGenerateDatabaseUsingCommandWhenDatabaseAlreadyExists(): void
    {
        $this->withSqliteDatabase(function (): void {
            $this->assertTrue(file_exists(database_path('database.sqlite')));

            $this->artisan('package:create-sqlite-db')
                ->assertOutputContains('File [@hypervel/database/database.sqlite] already exists')
                ->assertSuccessful();
        });
    }

    #[Test]
    public function itCanPretendToGenerateDatabaseUsingCommand(): void
    {
        $filesystem = new Filesystem;
        $temporaryPath = ParallelTesting::tempDir('CreateSqliteDbCommandTest');
        $databasePath = join_paths($temporaryPath, 'database');
        $originalDatabasePath = database_path();
        $filesystem->deleteDirectory($temporaryPath);
        $this->app->useDatabasePath($databasePath);

        try {
            $this->artisan('package:create-sqlite-db', ['--pretend' => true])
                ->assertOutputContains('database.sqlite] would be generated')
                ->assertSuccessful();

            $this->assertDirectoryDoesNotExist($databasePath);
        } finally {
            $this->app->useDatabasePath($originalDatabasePath);
            $filesystem->deleteDirectory($temporaryPath);
        }
    }

    #[Test]
    public function itCanGenerateDatabaseNamedZero(): void
    {
        $filesystem = new Filesystem;
        $database = database_path('0.sqlite');
        $filesystem->delete($database);

        try {
            $this->artisan('package:create-sqlite-db', ['--database' => '0'])
                ->assertOutputContains('File [@hypervel/database/0.sqlite] generated')
                ->assertSuccessful();

            $this->assertTrue($filesystem->exists($database));
        } finally {
            $filesystem->delete($database);
        }
    }
}
