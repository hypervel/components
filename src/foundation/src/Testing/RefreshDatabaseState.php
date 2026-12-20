<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use PDO;

class RefreshDatabaseState
{
    /**
     * The current SQLite in-memory database connections.
     *
     * @var array<string, PDO>
     */
    public static array $inMemoryConnections = [];

    /**
     * The settings used to open the retained SQLite connections.
     *
     * @internal
     * @var array<string, array<string, mixed>>
     */
    public static array $inMemoryConnectionConfigurations = [];

    /**
     * Indicates if the test database has been migrated.
     */
    public static bool $migrated = false;

    /**
     * Whether DatabaseTransactions has migrated the parallel worker's database.
     */
    public static bool $parallelDatabaseMigrated = false;

    /**
     * Indicates if a lazy refresh hook has been invoked.
     */
    public static bool $lazilyRefreshed = false;
}
