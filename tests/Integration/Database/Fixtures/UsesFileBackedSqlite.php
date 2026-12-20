<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\Fixtures;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;

use function touch;

trait UsesFileBackedSqlite
{
    private static ?string $sqliteDirectory = null;

    /**
     * Share one database across independent connections in this test class.
     */
    protected function sqliteDatabasePath(): string
    {
        if (self::$sqliteDirectory === null) {
            self::$sqliteDirectory = ParallelTesting::tempDir(class_basename(static::class));
            $filesystem = new Filesystem;
            $filesystem->deleteDirectory(self::$sqliteDirectory);
            $filesystem->ensureDirectoryExists(self::$sqliteDirectory);
            touch(self::$sqliteDirectory . '/database.sqlite');
        }

        return self::$sqliteDirectory . '/database.sqlite';
    }

    /**
     * Remove the file-backed database after its applications have shut down.
     */
    public static function tearDownAfterClass(): void
    {
        if (self::$sqliteDirectory !== null) {
            (new Filesystem)->deleteDirectory(self::$sqliteDirectory);
            self::$sqliteDirectory = null;
        }

        parent::tearDownAfterClass();
    }
}
