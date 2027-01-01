<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Concerns;

use Hypervel\Contracts\Console\Kernel as ConsoleKernelContract;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Foundation\Testing\DatabaseTransactions;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Foundation\Testing\RefreshDatabaseState;
use Hypervel\Support\Arr;
use Hypervel\Testbench\Attributes\ResetRefreshDatabaseState;
use Hypervel\Testbench\Database\MigrateProcessor;
use InvalidArgumentException;
use Throwable;

use function array_unshift;
use function Hypervel\Testbench\default_migration_path;
use function Hypervel\Testbench\load_migration_paths;
use function is_array;
use function is_bool;
use function is_string;

/**
 * @internal
 */
trait InteractsWithMigrations
{
    /**
     * List of cached migrators instances.
     *
     * @var array<int, MigrateProcessor>
     */
    protected array $cachedTestMigratorProcessors = [];

    protected bool $registeringMigrationPaths = false;

    /**
     * Teardown the test environment.
     */
    protected function tearDownInteractsWithMigrations(): void
    {
        $processors = $this->cachedTestMigratorProcessors;
        $this->cachedTestMigratorProcessors = [];
        $failure = null;

        if ($processors !== []) {
            if (static::usesRefreshDatabaseTestingConcern()) {
                ResetRefreshDatabaseState::run();
            }

            $this->forgetTablesToTruncate();
        }

        foreach ($processors as $migrator) {
            try {
                $migrator->rollback();
            } catch (Throwable $throwable) {
                $failure = Coroutine::preferCancellation($failure, $throwable);
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Define hooks to migrate the database before and after each test.
     *
     * @api
     *
     * @param array<int|string, mixed>|string $paths
     */
    protected function loadMigrationsFrom(array|string $paths): void
    {
        $app = $this->app;

        if (
            (is_string($paths) || Arr::isList($paths))
            && $this->shouldRegisterMigrationPaths()
        ) {
            /** @var list<string>|string $paths */
            load_migration_paths($app, $paths);

            return;
        }

        $this->runMigrationProcessor($app, $this->resolvePackageMigrationsOptions($paths));
    }

    /**
     * Determine whether migration paths should be registered for an upcoming migration.
     */
    protected function shouldRegisterMigrationPaths(): bool
    {
        return $this->registeringMigrationPaths && ! RefreshDatabaseState::$lazilyRefreshed;
    }

    /**
     * Resolve Package Migrations Artisan command options.
     *
     * @internal
     *
     * @param array<int|string, mixed>|string $paths
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    protected function resolvePackageMigrationsOptions(array|string $paths = []): array
    {
        // No paths means the default ones. The migration commands reject an empty list that is supplied.
        $options = match (true) {
            $paths === [] => [],
            is_string($paths) || Arr::isList($paths) => ['--path' => $paths],
            default => $paths,
        };

        if (isset($options['--realpath']) && ! is_bool($options['--realpath'])) {
            throw new InvalidArgumentException('Expect --realpath to be a boolean.');
        }

        $options['--realpath'] = true;

        // @phpstan-ignore return.type (an array that is not a list holds the command options by name)
        return $options;
    }

    /**
     * Migrate Hypervel's default migrations.
     *
     * @api
     *
     * @param array<string, mixed>|string $database
     */
    protected function loadHypervelMigrations(array|string $database = []): void
    {
        $app = $this->app;

        $options = $this->resolveHypervelMigrationsOptions($database);
        $options['--path'] = default_migration_path();
        $options['--realpath'] = true;

        $this->runMigrationProcessor($app, $options);
    }

    /**
     * Migrate all Hypervel migrations.
     *
     * @api
     *
     * @param array<string, mixed>|string $database
     */
    protected function runHypervelMigrations(array|string $database = []): void
    {
        $app = $this->app;

        $this->runMigrationProcessor($app, $this->resolveHypervelMigrationsOptions($database));
    }

    /**
     * Resolve Hypervel Migrations Artisan command options.
     *
     * @internal
     *
     * @param array<string, mixed>|string $database
     * @return array<string, mixed>
     */
    protected function resolveHypervelMigrationsOptions(array|string $database = []): array
    {
        return is_array($database) ? $database : ['--database' => $database];
    }

    /**
     * Run and retain a migration processor for teardown.
     *
     * @param array<string, mixed> $options
     */
    protected function runMigrationProcessor(ApplicationContract $app, array $options): void
    {
        /** @var null|string $requestedConnection */
        $requestedConnection = $options['--database'] ?? $app->make('db')->getDefaultConnection();
        $migrationConnection = Migrator::resolveMigrationConnectionName($requestedConnection);

        if ($migrationConnection !== null) {
            $options['--database'] ??= $requestedConnection ?? $migrationConnection;

            if (! $this->isTraitManagedDefaultConnection($app, $migrationConnection)) {
                $this->usesParallelTestingDatabase($app, $migrationConnection);
            }

            $this->alignParallelTestingConnection($app, $requestedConnection, $migrationConnection);
        }

        $migrator = new MigrateProcessor(
            $this,
            $app->make(Migrator::class),
            $options,
        );

        $this->forgetTablesToTruncate();

        try {
            $migrator->up();
        } catch (Throwable $throwable) {
            try {
                $migrator->rollback();
            } catch (Throwable $rollbackException) {
                $throwable = Coroutine::preferCancellation($throwable, $rollbackException);
            }

            throw $throwable;
        }

        array_unshift($this->cachedTestMigratorProcessors, $migrator);

        $this->resetApplicationArtisanCommands($app);
    }

    /**
     * Forget the table list when immediate migrations change a retained schema.
     */
    private function forgetTablesToTruncate(): void
    {
        if (static::usesTestingConcern(DatabaseTruncation::class)) {
            static::$allTables = []; // @phpstan-ignore staticProperty.notFound (provided by DatabaseTruncation, checked above)
        }
    }

    /**
     * Determine whether a database testing concern already owns the default connection.
     */
    protected function isTraitManagedDefaultConnection(ApplicationContract $app, string $connection): bool
    {
        $default = $app->make('config')->nullableString('database.default', null);

        if ($default === null || $default === '') {
            return false;
        }

        if (ConnectionName::parse($connection)->base !== ConnectionName::parse($default)->base) {
            return false;
        }

        return static::usesRefreshDatabaseTestingConcern()
            || static::usesTestingConcern(DatabaseMigrations::class)
            || static::usesTestingConcern(DatabaseTransactions::class)
            || static::usesTestingConcern(DatabaseTruncation::class);
    }

    /**
     * Reset artisan commands for the application.
     *
     * @internal
     */
    protected function resetApplicationArtisanCommands(ApplicationContract $app): void
    {
        $app->make(ConsoleKernelContract::class)->setArtisan(null);
    }
}
