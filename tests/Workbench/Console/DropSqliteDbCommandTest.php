<?php

declare(strict_types=1);

namespace Hypervel\Tests\Workbench\Console;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Testbench\Concerns\Database\InteractsWithSqliteDatabaseFile;
use Hypervel\Testbench\TestbenchServiceProvider;
use Hypervel\Testbench\TestCase;
use Hypervel\Workbench\WorkbenchServiceProvider;
use InvalidArgumentException;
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
            WorkbenchServiceProvider::class,
        ];
    }

    #[TestWith(['workbench:drop-sqlite-db --database'])]
    #[TestWith(['workbench:create-sqlite-db --force --database='])]
    #[TestWith(['workbench:drop-sqlite-db --database=.sqlite'])]
    #[TestWith(['workbench:create-sqlite-db --pretend --database=" .sqlite"'])]
    public function testInvalidFilenameCannotSelectTheDefaultDatabase(string $command): void
    {
        $this->withSqliteDatabase(function () use ($command): void {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Supply a SQLite filename');
            Artisan::call($command);
        });
    }

    #[Test]
    public function itCanDropDatabaseUsingCommand(): void
    {
        $this->withSqliteDatabase(function (): void {
            $this->assertTrue(file_exists(database_path('database.sqlite')));

            $this->artisan('workbench:drop-sqlite-db')
                ->assertOutputContains('File [@hypervel/database/database.sqlite] has been deleted')
                ->assertSuccessful();

            $this->assertFalse(file_exists(database_path('database.sqlite')));
        });
    }

    #[Test]
    public function itCannotDropDatabaseUsingCommandWhenDatabaseDoesntExists(): void
    {
        $this->withoutSqliteDatabase(function (): void {
            $this->assertFalse(file_exists(database_path('database.sqlite')));

            $this->artisan('workbench:drop-sqlite-db')
                ->assertOutputContains('File [@hypervel/database/database.sqlite] doesn\'t exist')
                ->assertSuccessful();
        });
    }
}
