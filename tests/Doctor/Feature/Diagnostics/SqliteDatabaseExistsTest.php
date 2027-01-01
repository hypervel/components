<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Doctor\Diagnostics\SqliteDatabaseExists;
use Hypervel\Doctor\Results\Link;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\File;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Doctor\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;

use function file_put_contents;
use function touch;

class SqliteDatabaseExistsTest extends TestCase
{
    use VerifiesDoubles;

    private string $basePath;

    /**
     * Create an isolated root for database files.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->basePath = ParallelTesting::tempDir('DoctorSqlite');
        File::deleteDirectory($this->basePath);
        File::makeDirectory($this->basePath, 0775, true);
        $this->app->setBasePath($this->basePath);
    }

    /**
     * Remove the temporary databases.
     */
    protected function tearDown(): void
    {
        try {
            File::deleteDirectory($this->basePath);
        } finally {
            parent::tearDown();
        }
    }

    public function testPassesWhenTheSqliteDatabaseFileExists(): void
    {
        $basePath = $this->basePath;
        mkdir($basePath . '/database');
        touch($basePath . '/database/database.sqlite');

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $basePath . '/database/database.sqlite',
        ]);

        $result = $this->app->makeTransient(SqliteDatabaseExists::class)->check();

        $this->assertSame('pass', $result->status->value);
        $this->assertSame($basePath . '/database/database.sqlite', $result->context['database']);
    }

    public function testARelativeFilenameIsInvalidSettingsAndNoFileIsOffered(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => 'database.sqlite',
        ]);

        $result = $this->app->makeTransient(SqliteDatabaseExists::class)->check();

        $this->assertSame('skip', $result->status->value);
        $this->assertSame('sqlite-database-exists.invalid', $result->code);
        $this->assertFalse($result->fixable);
    }

    public function testInvalidSplitDoesNotOfferToCreateADatabaseFile(): void
    {
        config([
            'database.default' => 'testing',
            'database.connections.testing' => [
                'driver' => 'sqlite',
                'database' => $this->basePath . '/base.sqlite',
                'write' => ['database' => $this->basePath . '/writer.sqlite'],
            ],
        ]);

        $this->assertSame('skip', $this->app->makeTransient(SqliteDatabaseExists::class)->check()->status->value);
    }

    #[DataProvider('splitDatabaseRoles')]
    public function testInspectsAndRepairsTheSelectedSplitDatabase(string $suffix, string $database): void
    {
        config([
            'database.default' => 'testing' . $suffix,
            'database.connections.testing' => [
                'driver' => 'sqlite', 'database' => $this->basePath . '/base.sqlite',
                'write' => ['database' => $this->basePath . '/writer.sqlite'],
                'read' => ['database' => $this->basePath . '/reader.sqlite'],
            ],
        ]);
        $diagnostic = $this->app->makeTransient(SqliteDatabaseExists::class);
        $result = $diagnostic->check();

        $this->assertSame('sqlite-database-exists.missing', $result->code);
        $this->assertSame($this->basePath . '/' . $database, $result->context['database']);
        $this->assertSame('pass', $diagnostic->fix($result)->status->value);
        $this->assertFileExists($this->basePath . '/' . $database);
        $this->assertFileDoesNotExist($this->basePath . '/base.sqlite');
        $this->assertSame('pass', $diagnostic->check()->status->value);
    }

    /**
     * Provide selected database roles and their effective paths.
     */
    public static function splitDatabaseRoles(): array
    {
        return [['', 'writer.sqlite'], ['::write', 'writer.sqlite'], ['::read', 'reader.sqlite']];
    }

    public function testRepairsMissingFilesInConfigurationOrder(): void
    {
        config([
            'database.default' => 'testing',
            'database.connections.testing' => [
                'driver' => 'sqlite',
                'read' => [],
                'write' => [
                    ['database' => ':memory:'],
                    ['database' => $this->basePath . '/first.sqlite'],
                    ['database' => $this->basePath . '/second.sqlite'],
                ],
            ],
        ]);

        $diagnostic = $this->app->makeTransient(SqliteDatabaseExists::class);
        foreach (['first.sqlite', 'second.sqlite'] as $file) {
            $result = $diagnostic->check();
            $this->assertSame($this->basePath . '/' . $file, $result->context['database']);
            $this->assertSame('pass', $diagnostic->fix($result)->status->value);
        }

        $this->assertSame('pass', $diagnostic->check()->status->value);
    }

    public function testReportsAMissingSqliteDatabaseFileAndCarriesThePathToTheFix(): void
    {
        $basePath = $this->basePath;

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $basePath . '/database/database.sqlite',
        ]);

        $diagnostic = $this->app->makeTransient(SqliteDatabaseExists::class);
        $result = $diagnostic->check();

        config(['database.connections.sqlite.database' => $basePath . '/database/changed.sqlite']);

        $fix = $diagnostic->fix($result);

        $this->assertSame('fail', $result->status->value);
        $this->assertTrue($result->fixable);
        $this->assertSame($basePath . '/database/database.sqlite', $result->context['database']);
        $this->assertEquals([Link::docs('database', 'configuration')], $result->links);
        $this->assertSame('pass', $fix->status->value);
        $this->assertFileExists($basePath . '/database/database.sqlite');
        $this->assertFileDoesNotExist($basePath . '/database/changed.sqlite');
    }

    #[DataProvider('nonFileDatabases')]
    public function testDoesNotOfferToCreateMemoryDatabasesOrUris(string $database, string $code): void
    {
        config([
            'database.default' => 'analytics',
            'database.connections.analytics' => ['driver' => 'sqlite', 'database' => $database],
        ]);

        $result = $this->app->makeTransient(SqliteDatabaseExists::class)->check();

        $this->assertSame('skip', $result->status->value);
        $this->assertSame('sqlite-database-exists.' . $code, $result->code);
        $this->assertFalse($result->fixable);
        $this->assertSame([], File::files($this->basePath));
    }

    /**
     * Provide SQLite memory names and connector-owned URI modes.
     */
    public static function nonFileDatabases(): array
    {
        return [
            [':memory:', 'not-file'],
            ['file::memory:?cache=shared', 'not-file'],
            ['file:analytics?mode=memory&cache=shared', 'not-file'],
            ['file:analytics.sqlite?mode=ro', 'uri'],
            ['file:analytics.sqlite?mode=rwc', 'uri'],
        ];
    }

    public function testUsesTheNormalizedDriverFromADatabaseUrl(): void
    {
        $database = $this->basePath . '/analytics.sqlite';
        touch($database);
        config([
            'database.default' => 'analytics',
            'database.connections.analytics' => ['driver' => 'mysql', 'url' => 'sqlite:///' . $database],
        ]);

        $result = $this->app->makeTransient(SqliteDatabaseExists::class)->check();

        $this->assertSame('pass', $result->status->value);
        $this->assertSame($database, $result->context['database']);
    }

    public function testRepairPreservesAFileCreatedAfterItsInitialCheck(): void
    {
        $database = $this->basePath . '/database.sqlite';
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $database,
        ]);
        $files = Double::for(new Filesystem)->passthru();
        $files->expects('ensureDirectoryExists')->with($this->basePath)->resolves(static function () use ($database): void {
            file_put_contents($database, 'database created by another process');
        });
        $this->app->instance('files', $files);
        $diagnostic = $this->app->makeTransient(SqliteDatabaseExists::class);
        $result = $diagnostic->check();

        $fix = $diagnostic->fix($result);

        $this->assertSame('sqlite-database-exists.fix.already-exists', $fix->code);
        $this->assertSame('database created by another process', file_get_contents($database));
    }
}
