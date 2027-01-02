<?php

declare(strict_types=1);

namespace Hypervel\Testing\Concerns;

use Hypervel\Contracts\Config\Repository as ConfigContract;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\QueryException;
use Hypervel\Database\SQLiteDatabase;
use Hypervel\Foundation\Testing;
use Hypervel\Foundation\Testing\ParallelDatabaseConfiguration;
use Hypervel\Support\Arr;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\ParallelTesting;
use Hypervel\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

use function is_string;
use function str_ends_with;

trait TestDatabases
{
    /**
     * The test databases known to exist, keyed by connection and database name.
     *
     * Databases are only recreated or dropped by the runner's own process, so a worker never has to forget one.
     *
     * @var array<string, array<string, true>>
     */
    protected static array $existingTestDatabases = [];

    /**
     * Boot a test database.
     */
    protected function bootTestDatabase(): void
    {
        ParallelTesting::setUpProcess(function () {
            $this->whenNotUsingInMemoryDatabase(function (string $database) {
                if (ParallelTesting::option('recreate_databases')) {
                    Schema::dropDatabaseIfExists(
                        $this->testDatabase($database)
                    );
                }
            });
        });

        ParallelTesting::setUpTestCase(function ($testCase) {
            $uses = class_uses_recursive($testCase::class);

            $databaseTraits = [
                Testing\DatabaseMigrations::class,
                Testing\DatabaseTransactions::class,
                Testing\DatabaseTruncation::class,
                Testing\RefreshDatabase::class,
            ];

            if (Arr::hasAny($uses, $databaseTraits) && ! ParallelTesting::option('without_databases')) {
                $this->whenNotUsingInMemoryDatabase(function (string $database) use ($uses) {
                    [$testDatabase, $created] = $this->ensureTestDatabaseExists($database);

                    $this->switchToDatabase($testDatabase);

                    if ($created) {
                        Testing\RefreshDatabaseState::$migratedParallelDatabase = null;
                        ParallelTesting::callSetUpTestDatabaseBeforeMigratingCallbacks($testDatabase);
                    }

                    if (isset($uses[Testing\DatabaseTransactions::class])) {
                        $this->ensureSchemaIsUpToDate();
                    }

                    if ($created) {
                        ParallelTesting::callSetUpTestDatabaseCallbacks($testDatabase);
                    }
                });
            }
        });

        ParallelTesting::tearDownProcess(function () {
            $this->whenNotUsingInMemoryDatabase(function (string $database) {
                if (ParallelTesting::option('drop_databases')) {
                    Schema::dropDatabaseIfExists(
                        $this->testDatabase($database)
                    );
                }
            });
        });
    }

    /**
     * Ensure a test database exists and return its name.
     *
     * @return array{string, bool}
     */
    protected function ensureTestDatabaseExists(string $database): array
    {
        $testDatabase = $this->testDatabase($database);
        $connection = config()->string('database.default');

        if (isset(static::$existingTestDatabases[$connection][$testDatabase])) {
            return [$testDatabase, false];
        }

        $created = false;

        try {
            $this->usingDatabase($testDatabase, function () {
                Schema::hasTable('dummy');
            });
        } catch (QueryException) {
            $this->usingDatabase($database, function () use ($testDatabase) {
                Schema::dropDatabaseIfExists($testDatabase);
                Schema::createDatabase($testDatabase);
            });

            $created = true;
        }

        static::$existingTestDatabases[$connection][$testDatabase] = true;

        return [$testDatabase, $created];
    }

    /**
     * Ensure the current database test schema is up to date.
     */
    protected function ensureSchemaIsUpToDate(): void
    {
        $config = config();
        $connection = $config->string('database.default');
        $database = ConnectionName::parse($connection)->configuration($config)['database'] ?? null;
        if (! is_string($database)) {
            throw new InvalidArgumentException("The database for connection [{$connection}] must be a string.");
        }

        $target = [$connection, $database];

        if (Testing\RefreshDatabaseState::$migratedParallelDatabase === $target) {
            return;
        }

        if (Artisan::call('migrate') !== 0) {
            throw new RuntimeException('Unable to migrate the parallel test database.');
        }

        Testing\RefreshDatabaseState::$migratedParallelDatabase = $target;
    }

    /**
     * Run the given callable using the given database.
     */
    protected function usingDatabase(string $database, callable $callable): void
    {
        $original = DB::getConfig('database');

        try {
            $this->switchToDatabase($database);
            $callable();
        } finally {
            $this->switchToDatabase($original);
        }
    }

    /**
     * Apply the given callback when tests are not using in-memory database.
     */
    protected function whenNotUsingInMemoryDatabase(callable $callback): void
    {
        if (ParallelTesting::option('without_databases')) {
            return;
        }

        /** @var ConfigContract $config */
        $config = config();
        $default = $config->string('database.default');
        ParallelDatabaseConfiguration::normalize(ConnectionName::parse($default)->configuration($config));

        /** @var string $database */
        $database = DB::getConfig('database');

        if (DB::getConfig('driver') === 'sqlite') {
            if (SQLiteDatabase::isInMemory($database)) {
                return;
            }

            if (SQLiteDatabase::isUri($database)) {
                throw new InvalidArgumentException(
                    'SQLite URI databases cannot be automatically managed during parallel testing. '
                    . 'Configure a plain filesystem path or run with --without-databases.'
                );
            }
        }

        $callback($database);
    }

    /**
     * Switch to the given database.
     */
    protected function switchToDatabase(string $database): void
    {
        DB::purge();

        /** @var ConfigContract $config */
        $config = config();
        $default = $config->string('database.default');
        $configuration = ParallelDatabaseConfiguration::normalize(ConnectionName::parse($default)->configuration($config));
        $configuration['database'] = $database;

        ParallelDatabaseConfiguration::replaceConnection($config, $default, $configuration);
    }

    /**
     * Get the test database name.
     */
    protected function testDatabase(string $database): string
    {
        $token = ParallelTesting::token();
        $suffix = "_test_{$token}";

        return str_ends_with($database, $suffix)
            ? $database
            : "{$database}{$suffix}";
    }
}
