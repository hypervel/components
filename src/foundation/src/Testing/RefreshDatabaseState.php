<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use PDO;

class RefreshDatabaseState
{
    /**
     * The current SQLite in-memory database connections.
     *
     * @var array<array-key, PDO>
     */
    public static array $inMemoryConnections = [];

    /**
     * The settings used to open the retained SQLite connections.
     *
     * @internal
     * @var array<array-key, array<string, mixed>>
     */
    public static array $inMemoryConnectionConfigurations = [];

    /**
     * Indicates if the test database has been migrated.
     */
    public static bool $migrated = false;

    /**
     * The last connection and database migrated by DatabaseTransactions in this worker.
     *
     * @internal
     * @var null|array{string, string}
     */
    public static ?array $migratedParallelDatabase = null;

    /**
     * Indicates if a lazy refresh hook has been invoked.
     */
    public static bool $lazilyRefreshed = false;
}
