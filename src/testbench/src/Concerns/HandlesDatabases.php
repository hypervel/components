<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Concerns;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Events\DatabaseRefreshed;
use Hypervel\Database\SQLiteDatabase;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Foundation\Testing\DatabaseTransactions;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Testbench\Attributes\DefineDatabase;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Testbench\Features\TestingFeature;

use function Hypervel\Testbench\hypervel_or_fail;

/**
 * @internal
 */
trait HandlesDatabases
{
    /**
     * Setup database requirements.
     *
     * @internal
     *
     * @param Closure():void $callback
     */
    protected function setUpDatabaseRequirements(Closure $callback): void
    {
        $app = hypervel_or_fail($this->app);

        $prepareDatabase = TestingFeature::once($this->ensureParallelDatabaseExists(...));
        // Dispatch directly so matching requirements can prepare the worker database before checking its version.
        foreach ($this->resolvePhpUnitAttributes()->get(RequiresDatabase::class, []) as $requirement) {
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
        $uses = static::cachedUsesForTestCase();
        if (isset($uses[RefreshDatabase::class])
            || isset($uses[DatabaseMigrations::class])
            || isset($uses[DatabaseTruncation::class])
            || isset($uses[DatabaseTransactions::class])) {
            $prepareDatabase();
        }

        $app->make('events')->listen(DatabaseRefreshed::class, function () {
            $this->defineDatabaseMigrationsAfterDatabaseRefreshed();
        });

        if (static::usesTestingConcern(WithHypervelMigrations::class)) {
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

        $callback();

        $attributeCallbacks->handle();

        TestingFeature::run(
            testCase: $this,
            default: fn () => $this->defineDatabaseSeeders(),
        );
    }

    /**
     * Determine if using in-memory SQLite database connection.
     *
     * @api
     */
    protected function usesSqliteInMemoryDatabaseConnection(?string $connection = null): bool
    {
        $app = hypervel_or_fail($this->app);

        /** @var Repository $config */
        $config = $app->make('config');

        $connection ??= $config->nullableString('database.default', null);

        $configuration = $config->nullableArray("database.connections.{$connection}", null);

        return $configuration !== null
            && SQLiteDatabase::isInMemoryConfiguration($configuration);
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
