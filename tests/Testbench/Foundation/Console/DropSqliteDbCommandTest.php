<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Foundation\Console;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Testbench\Concerns\Database\InteractsWithSqliteDatabaseFile;
use Hypervel\Testbench\TestbenchServiceProvider;
use Hypervel\Testbench\TestCase;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

use function file_exists;

class DropSqliteDbCommandTest extends TestCase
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
    public function itCanDropDatabaseUsingCommand(): void
    {
        $this->withSqliteDatabase(function (): void {
            $this->assertTrue(file_exists(database_path('database.sqlite')));

            $this->artisan('package:drop-sqlite-db')
                ->assertOutputContains('File [@hypervel/database/database.sqlite] has been deleted')
                ->assertSuccessful();

            $this->assertFalse(file_exists(database_path('database.sqlite')));
        });
    }

    #[Test]
    public function itCanPretendToDropDatabaseUsingCommand(): void
    {
        $this->withSqliteDatabase(function (): void {
            $this->artisan('package:drop-sqlite-db', ['--pretend' => true])
                ->assertOutputContains('File [@hypervel/database/database.sqlite] would be deleted')
                ->assertSuccessful();

            $this->assertTrue(file_exists(database_path('database.sqlite')));
        });
    }

    #[Test]
    public function itCannotDropDatabaseUsingCommandWhenDatabaseDoesntExists(): void
    {
        $this->withoutSqliteDatabase(function (): void {
            $this->assertFalse(file_exists(database_path('database.sqlite')));

            $this->artisan('package:drop-sqlite-db')
                ->assertOutputContains('File [@hypervel/database/database.sqlite] doesn\'t exist')
                ->assertSuccessful();
        });
    }

    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['0.sqlite.copy'])]
    public function itAppendsTheExtensionToTheWholeDatabaseName(string $name): void
    {
        $filesystem = new Filesystem;
        $database = database_path("{$name}.sqlite");
        $filesystem->put($database, '');

        try {
            $this->artisan('package:drop-sqlite-db', ['--database' => $name])
                ->assertOutputContains("File [@hypervel/database/{$name}.sqlite] has been deleted")
                ->assertSuccessful();

            $this->assertFalse($filesystem->exists($database));
        } finally {
            $filesystem->delete($database);
        }
    }
}
