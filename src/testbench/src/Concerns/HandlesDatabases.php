<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Concerns;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Events\DatabaseRefreshed;
use Hypervel\Database\SQLiteDatabase;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Foundation\Testing\DatabaseTransactions;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Foundation\Testing\LazilyRefreshDatabase;
use Hypervel\Foundation\Testing\ParallelDatabaseConfiguration;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Foundation\Testing\RefreshDatabaseState;
use Hypervel\Support\Env;
use Hypervel\Testbench\Attributes\DefineDatabase;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Testbench\Features\FeaturesCollection;
use Hypervel\Testbench\Features\TestingFeature;

use function array_replace;
use function array_unique;
use function array_values;
use function Hypervel\Testbench\hypervel_or_fail;
use function is_array;
use function is_string;
use function json_encode;
use function sort;

/**
 * @internal
 */
trait HandlesDatabases
{
    /**
     * The parallel testing databases prepared by the current process.
     *
     * Intentionally process-lifetime across tests in the same parallel worker so each
     * independent Testbench database is recreated once per worker, not before every test.
     *
     * @var array<string, true>
     */
    protected static array $parallelTestingDatabases = [];

    /**
     * Callbacks that may make the first query on a lazily refreshed database.
     *
     * @var null|FeaturesCollection<int, mixed>
     */
    private ?FeaturesCollection $deferredDatabaseCallbacks = null;

    private bool $databaseSeedersPending = false;

    /**
     * Setup database requirements.
     *
     * @internal
     *
     * @param Closure():void $callback
     */
    protected function setUpDatabaseRequirements(Closure $callback): void
    {
        $app = hypervel_or_fail($this->app ?? null);
        $uses = static::cachedUsesForTestCase();
        $this->deferredDatabaseCallbacks = null;
        $this->databaseSeedersPending = false;

        $prepareDatabase = TestingFeature::once($this->ensureParallelDatabaseExists(...));
        // Dispatch directly so matching requirements can prepare the worker database before checking its version.
        foreach ($this->resolvePhpUnitAttributes()->get(RequiresDatabase::class, []) as $requirement) {
            // @phpstan-ignore method.notFound (the collection holds RequiresDatabase attributes)
            $requirement->handle(
                $app,
                fn ($method, $parameters) => $this->{$method}(...$parameters),
                function (ConnectionInterface $connection) use ($prepareDatabase): void {
                    if ($this->usesParallelDatabase($connection)) {
                        $prepareDatabase();
                    }
                },
            );
        }

        // Migration hooks may query before the database traits run.
        $usesMigrations = isset($uses[RefreshDatabase::class])
            || isset($uses[DatabaseMigrations::class])
            || isset($uses[DatabaseTruncation::class]);

        if ($usesMigrations || isset($uses[DatabaseTransactions::class])) {
            $prepareDatabase();
        }

        $app->make('events')->listen(DatabaseRefreshed::class, function () {
            $this->defineDatabaseMigrationsAfterDatabaseRefreshed();
        });

        $this->registeringMigrationPaths = $usesMigrations;

        try {
            if (isset($uses[WithHypervelMigrations::class])) {
                $this->prepareHypervelMigrations(); /* @phpstan-ignore method.notFound (provided by WithHypervelMigrations, checked above) */
            }

            TestingFeature::run(
                testCase: $this,
                attribute: fn () => $this->parseTestMethodAttributes($app, WithMigration::class),
            );

            $attributeCallbacks = TestingFeature::run(
                testCase: $this,
                default: function () {
                    $this->defineDatabaseMigrations();
                    $this->beforeApplicationDestroyed(fn () => $this->destroyDatabaseMigrations());
                },
                attribute: fn () => $this->parseTestMethodAttributes($app, DefineDatabase::class),
            )->get('attribute');
        } finally {
            $this->registeringMigrationPaths = false;
        }

        if (isset($uses[LazilyRefreshDatabase::class])) {
            $this->deferredDatabaseCallbacks = $attributeCallbacks;
            $callback();
            return;
        }

        $callback();
        $attributeCallbacks->handle();

        $this->setUpDatabaseSeeders(defer: isset($uses[RefreshDatabase::class]) && $this->runsTestsInCoroutine());
    }

    /**
     * Run deferred definitions once the first query can start the test transaction.
     */
    protected function afterRegisteringLazyDatabaseRefresh(): void
    {
        $callbacks = $this->deferredDatabaseCallbacks;
        $this->deferredDatabaseCallbacks = null;

        if ($callbacks === null) {
            return;
        }

        $this->registeringMigrationPaths = ! RefreshDatabaseState::$migrated;

        try {
            $callbacks->handle();
        } finally {
            $this->registeringMigrationPaths = false;
        }

        $this->setUpDatabaseSeeders(defer: ! RefreshDatabaseState::$lazilyRefreshed);
    }

    /**
     * Wait for the wrapper transaction if database refresh is still pending.
     */
    private function setUpDatabaseSeeders(bool $defer): void
    {
        if ($defer) {
            $this->databaseSeedersPending = true;
        } else {
            $this->defineDatabaseSeeders();
        }
    }

    /**
     * Run deferred seeders inside the test transaction, keeping them pending if refresh fails.
     */
    protected function runPendingDatabaseSeeders(): void
    {
        if ($this->databaseSeedersPending) {
            $this->defineDatabaseSeeders();
            $this->databaseSeedersPending = false;
        }
    }

    /**
     * Determine if using in-memory SQLite database connection.
     *
     * @api
     */
    protected function usesSqliteInMemoryDatabaseConnection(?string $connection = null): bool
    {
        $app = hypervel_or_fail($this->app ?? null);

        /** @var Repository $config */
        $config = $app->make('config');

        $connection ??= $config->nullableString('database.default', null);

        if ($connection === null) {
            return false;
        }

        $configuration = $config->array('database.connections', [])[ConnectionName::parse($connection)->base] ?? null;

        return $configuration !== null
            && SQLiteDatabase::isInMemoryConfiguration($configuration);
    }

    /**
     * Use a separate database for each parallel testing process on the given connection.
     *
     * Hypervel's parallel database setup only manages the default connection automatically.
     * This is called automatically for migration targets; call it from `defineEnvironment()`
     * when replacing the default connection there or building a schema on another connection
     * directly. Independent Testbench databases are dropped and recreated the first time the
     * current process uses them, while the framework-managed worker database is preserved intact.
     *
     * @api
     */
    protected function usesParallelTestingDatabase(ApplicationContract $app, ?string $connection = null): void
    {
        $token = $this->parallelTestingDatabaseToken();

        if ($token === null) {
            return;
        }

        /** @var Repository $config */
        $config = $app->make('config');
        $default = $config->nullableString('database.default', null);
        $defaultBase = $default !== null && $default !== ''
            ? ConnectionName::parse($default)->base
            : null;

        $connection ??= $default;

        if ($connection === null || $connection === '') {
            return;
        }

        $base = ConnectionName::parse($connection)->base;
        $declaredConfiguration = $config->array('database.connections', [])[$base] ?? null;

        if ($declaredConfiguration === null) {
            return;
        }

        $configuration = $this->normalizeParallelDatabaseConfiguration($declaredConfiguration);
        $driver = $configuration['driver'] ?? null;
        $database = $configuration['database'] ?? null;

        if (! is_string($database) || ! $this->shouldManageParallelDatabase($driver, $database)) {
            return;
        }

        $testDatabase = $this->parallelTestDatabase($database, $token);
        $targetConfiguration = [...$configuration, 'database' => $testDatabase];
        $identity = $this->parallelDatabaseIdentity($driver, $testDatabase, $targetConfiguration);
        $databaseManager = $app->make('db');

        // Preserve any worker database managed through the default connection without dropping it.
        if ($this->matchesDefaultParallelDatabase($config, $defaultBase, $base, $targetConfiguration, $identity)) {
            if ($targetConfiguration !== $declaredConfiguration) {
                ParallelDatabaseConfiguration::replaceConnection($config, $base, $targetConfiguration);
                $databaseManager->purge($connection);
            }

            if (! isset(static::$parallelTestingDatabases[$identity])) {
                $this->ensureParallelDatabaseExistsFor($app, $connection, $targetConfiguration, $token);

                static::$parallelTestingDatabases[$identity] = true;
            }

            return;
        }

        $baseConfiguration = [...$configuration, 'database' => $this->parallelDatabaseBaseName($database, $token)];
        $configUpdated = false;

        try {
            if (! isset(static::$parallelTestingDatabases[$identity])) {
                if ($baseConfiguration !== $declaredConfiguration) {
                    $configUpdated = true;
                    ParallelDatabaseConfiguration::replaceConnection($config, $base, $baseConfiguration);
                    $databaseManager->purge($connection);
                }

                $schema = $databaseManager->connection($connection)->getSchemaBuilder();
                $schema->dropDatabaseIfExists($testDatabase);
                $schema->createDatabase($testDatabase);

                static::$parallelTestingDatabases[$identity] = true;
            }
        } finally {
            if ($configUpdated || $targetConfiguration !== $declaredConfiguration) {
                ParallelDatabaseConfiguration::replaceConnection($config, $base, $targetConfiguration);
                $databaseManager->purge($connection);
            }
        }
    }

    /**
     * Align a routed runtime connection with its provisioned migration target without running DDL through it.
     */
    protected function alignParallelTestingConnection(
        ApplicationContract $app,
        ?string $requestedConnection,
        string $migrationConnection
    ): void {
        if ($requestedConnection === null || $requestedConnection === '') {
            return;
        }

        $requestedBase = ConnectionName::parse($requestedConnection)->base;
        $migrationBase = ConnectionName::parse($migrationConnection)->base;

        if ($requestedBase === $migrationBase) {
            return;
        }

        $token = $this->parallelTestingDatabaseToken();

        if ($token === null) {
            return;
        }

        /** @var Repository $config */
        $config = $app->make('config');
        $connections = $config->array('database.connections', []);
        $declaredRequested = $connections[$requestedBase] ?? null;
        $declaredMigration = $connections[$migrationBase] ?? null;

        if ($declaredRequested === null || $declaredMigration === null) {
            return;
        }

        $requestedConfiguration = $this->normalizeParallelDatabaseConfiguration($declaredRequested);
        $migrationConfiguration = $this->normalizeParallelDatabaseConfiguration($declaredMigration);
        $requestedDriver = $requestedConfiguration['driver'] ?? null;
        $requestedDatabase = $requestedConfiguration['database'] ?? null;

        if (! is_string($requestedDatabase) || ! $this->shouldManageParallelDatabase($requestedDriver, $requestedDatabase)) {
            return;
        }

        $targetDatabase = $this->parallelTestDatabase($requestedDatabase, $token);

        if ($requestedDriver !== ($migrationConfiguration['driver'] ?? null)
            || $targetDatabase !== ($migrationConfiguration['database'] ?? null)) {
            return;
        }

        $targetConfiguration = [...$requestedConfiguration, 'database' => $targetDatabase];

        if ($targetConfiguration !== $declaredRequested) {
            ParallelDatabaseConfiguration::replaceConnection($config, $requestedBase, $targetConfiguration);
            $app->make('db')->purge($requestedBase);
        }
    }

    /**
     * Resolve the active parallel testing worker token when parallel database management is enabled.
     */
    private function parallelTestingDatabaseToken(): ?string
    {
        if (! empty($_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES'])) {
            return null;
        }

        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (the parallel test runner sets each process's token in its environment)
        $token = Env::get('TEST_TOKEN');

        if ($token === null) {
            return null;
        }

        $token = (string) $token;

        return $token === '' ? null : $token;
    }

    /**
     * Determine whether the target matches the default connection's parallel worker database.
     *
     * @param array<string, mixed> $targetConfiguration
     */
    private function matchesDefaultParallelDatabase(
        Repository $config,
        ?string $defaultBase,
        string $connection,
        array $targetConfiguration,
        string $identity
    ): bool {
        if ($defaultBase === null) {
            return false;
        }

        $declaredDefault = $config->array('database.connections', [])[$defaultBase] ?? null;

        if ($declaredDefault === null) {
            return false;
        }

        $defaultConfiguration = $this->normalizeParallelDatabaseConfiguration($declaredDefault);
        $defaultDriver = $defaultConfiguration['driver'] ?? null;
        $defaultDatabase = $defaultConfiguration['database'] ?? null;

        if (! is_string($defaultDatabase) || ! $this->shouldManageParallelDatabase($defaultDriver, $defaultDatabase)) {
            return false;
        }

        if (($targetConfiguration['driver'] ?? null) !== $defaultDriver
            || ($targetConfiguration['database'] ?? null) !== $defaultDatabase) {
            return false;
        }

        $targetMigrationBase = is_string($targetConfiguration['migrations_connection'] ?? null)
            && $targetConfiguration['migrations_connection'] !== ''
            ? ConnectionName::parse($targetConfiguration['migrations_connection'])->base
            : $connection;
        $defaultMigrationBase = is_string($defaultConfiguration['migrations_connection'] ?? null)
            && $defaultConfiguration['migrations_connection'] !== ''
            ? ConnectionName::parse($defaultConfiguration['migrations_connection'])->base
            : $defaultBase;

        if ($targetMigrationBase === $defaultMigrationBase) {
            return true;
        }

        return $identity === $this->parallelDatabaseIdentity($defaultDriver, $defaultDatabase, $defaultConfiguration);
    }

    /**
     * Build a process-lifetime identity key for a parallel worker database.
     *
     * @param array<string, mixed> $configuration
     */
    private function parallelDatabaseIdentity(mixed $driver, string $database, array $configuration): string
    {
        if ($driver === 'sqlite') {
            return "sqlite:{$database}";
        }

        $write = isset($configuration['read']) ? ($configuration['write'] ?? null) : null;
        $endpoints = is_array($write)
            ? (isset($write[0]) ? $write : [$write])
            : [[]];
        $addresses = [];

        foreach ($endpoints as $endpoint) {
            if (is_array($endpoint)) {
                $addresses[] = json_encode(
                    $this->parallelDatabaseAddress(array_replace($configuration, $endpoint)),
                    JSON_THROW_ON_ERROR,
                );
            }
        }

        sort($addresses, SORT_STRING);

        return json_encode([$driver, $database, array_values(array_unique($addresses))], JSON_THROW_ON_ERROR);
    }

    /**
     * Define database migrations.
     *
     * @api
     */
    protected function defineDatabaseMigrations(): void
    {
        // Define database migrations.
    }

    /**
     * Define database migrations after database refreshed.
     *
     * @api
     */
    protected function defineDatabaseMigrationsAfterDatabaseRefreshed(): void
    {
        // Define database migrations after database refreshed.
    }

    /**
     * Destroy database migrations.
     *
     * @api
     */
    protected function destroyDatabaseMigrations(): void
    {
        // Destroy database migrations.
    }

    /**
     * Define database seeders.
     *
     * @api
     */
    protected function defineDatabaseSeeders(): void
    {
        // Define database seeders.
    }
}
