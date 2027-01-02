<?php

declare(strict_types=1);

namespace Hypervel\Database;

use Faker\Factory as FakerFactory;
use Faker\Generator as FakerGenerator;
use Hypervel\Console\GeneratorPaths;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Database\ConcurrencyErrorDetector as ConcurrencyErrorDetectorContract;
use Hypervel\Contracts\Database\LostConnectionDetector as LostConnectionDetectorContract;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Queue\EntityResolver;
use Hypervel\Core\Events\BeforeServerFork;
use Hypervel\Core\Events\BeforeWorkerStart;
use Hypervel\Core\Events\TaskTerminated;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\Console\DbCommand;
use Hypervel\Database\Console\DumpCommand;
use Hypervel\Database\Console\Factories\FactoryMakeCommand;
use Hypervel\Database\Console\Migrations\FreshCommand;
use Hypervel\Database\Console\Migrations\InstallCommand;
use Hypervel\Database\Console\Migrations\MigrateCommand;
use Hypervel\Database\Console\Migrations\MigrateMakeCommand;
use Hypervel\Database\Console\Migrations\RefreshCommand;
use Hypervel\Database\Console\Migrations\ResetCommand;
use Hypervel\Database\Console\Migrations\RollbackCommand;
use Hypervel\Database\Console\Migrations\StatusCommand;
use Hypervel\Database\Console\MonitorCommand;
use Hypervel\Database\Console\PruneCommand;
use Hypervel\Database\Console\Seeds\SeedCommand;
use Hypervel\Database\Console\Seeds\SeederMakeCommand;
use Hypervel\Database\Console\ShowCommand;
use Hypervel\Database\Console\ShowModelCommand;
use Hypervel\Database\Console\TableCommand;
use Hypervel\Database\Console\WipeCommand;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\QueueEntityResolver;
use Hypervel\Database\Listeners\DatabaseConnectionLifecycleListener;
use Hypervel\Database\Migrations\DatabaseMigrationRepository;
use Hypervel\Database\Migrations\MigrationCreator;
use Hypervel\Database\Migrations\MigrationTarget;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Database\Schema\SchemaProxy;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Support\ServiceProvider;
use Swoole\Constant;

use function class_exists;

class DatabaseServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     */
    public function register(): void
    {
        // Application rebuilds must reset model boot state without relying on test cleanup.
        // Models must not boot until boot() installs their resolver and event dispatcher.
        Model::clearBootedModels();

        $this->registerConnectionServices();
        $this->registerFakerGenerator();
        $this->registerQueueableEntityResolver();

        $this->app->singleton('db.resolver', fn ($app) => $app->make(ConnectionResolver::class));

        $this->app->singleton('migration.repository', function ($app) {
            return new DatabaseMigrationRepository(
                $app->make('db'),
                $app->make('config')->string('database.migrations.table'),
            );
        });

        $this->app->singleton('migrator', static function (Container $app): Migrator {
            return new Migrator(
                $app->make('migration.repository'),
                $app->make('db'),
                $app->make('files'),
                $app->make(MigrationTarget::class),
                $app->make(ConnectionScope::class),
                static fn (): ?Dispatcher => $app->bound(Dispatcher::class) ? $app->make(Dispatcher::class) : null,
            );
        });

        $this->app->singleton('migration.creator', static function (Application $app): MigrationCreator {
            return new MigrationCreator($app->make('files'), $app->make(GeneratorPaths::class)->root . '/stubs');
        });

        $this->commands([
            DbCommand::class,
            DumpCommand::class,
            FactoryMakeCommand::class,
            FreshCommand::class,
            InstallCommand::class,
            MigrateCommand::class,
            MigrateMakeCommand::class,
            MonitorCommand::class,
            PruneCommand::class,
            RefreshCommand::class,
            ResetCommand::class,
            RollbackCommand::class,
            SeedCommand::class,
            SeederMakeCommand::class,
            ShowCommand::class,
            ShowModelCommand::class,
            StatusCommand::class,
            TableCommand::class,
            WipeCommand::class,
        ]);
    }

    /**
     * Register the primary database bindings.
     */
    protected function registerConnectionServices(): void
    {
        $this->app->singletonIf(
            ConcurrencyErrorDetectorContract::class,
            ConcurrencyErrorDetector::class,
        );

        $this->app->singletonIf(
            LostConnectionDetectorContract::class,
            LostConnectionDetector::class,
        );

        $this->app->singleton('db.factory', function ($app) {
            return new ConnectionFactory($app);
        });

        // Bind the resolver alone. A shared service that receives a connection keeps the first caller's session.
        $this->app->singleton('db', function ($app) {
            return new DatabaseManager($app, $app->make('db.factory'));
        });

        $this->app->singleton('db.schema', function ($app) {
            return new SchemaProxy($app);
        });

        $this->app->singleton('db.transactions', function () {
            return new DatabaseTransactionsManager;
        });
    }

    /**
     * Register the Faker Generator instance in the container.
     *
     * Scoped (not singleton) because Faker's Generator carries mutable state:
     * the unique() tracker accumulates generated values, and seed() calls
     * mt_srand() which is process-global. A worker-lifetime singleton would
     * bleed this state across concurrent coroutines. Scoping gives each
     * coroutine its own Generator instance — the unique tracker dies with
     * the coroutine, and no cross-request interference occurs.
     *
     * Note: seed() calls mt_srand() which is process-global and cannot be
     * scoped to a coroutine. Avoid calling $faker->seed() in production
     * code running under Swoole — it will affect randomness for all
     * concurrent requests in the worker.
     */
    protected function registerFakerGenerator(): void
    {
        if (! class_exists(FakerGenerator::class)) {
            return;
        }

        $this->app->scoped(FakerGenerator::class, function ($app, $parameters) {
            $locale = $parameters['locale'] ?? $app->make('config')->string('app.faker_locale');

            return FakerFactory::create($locale);
        });
    }

    /**
     * Register the queueable entity resolver implementation.
     */
    protected function registerQueueableEntityResolver(): void
    {
        $this->app->singleton(EntityResolver::class, QueueEntityResolver::class);
    }

    /**
     * Bootstrap the service provider.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $registrations = $this->app->make(ProviderRegistrations::class);
            $registrations->registerStubDirectory(__DIR__ . '/Console/Factories/stubs');
            $registrations->registerStubDirectory(__DIR__ . '/Console/Seeds/stubs');
            $registrations->registerStubDirectory(__DIR__ . '/Migrations/stubs');
        }

        Model::setConnectionResolver($this->app->make('db'));
        Model::setEventDispatcher($this->app->make('events'));

        $events = $this->app->make('events');
        $listener = fn (): DatabaseConnectionLifecycleListener => $this->app->make(
            DatabaseConnectionLifecycleListener::class
        );

        if (! $this->app->make('config')->boolean(
            'server.settings.' . Constant::OPTION_TASK_ENABLE_COROUTINE
        )) {
            $events->listen(TaskTerminated::class, function () use ($listener): void {
                $listener()->releaseTaskConnections();
            });
        }

        $events->listen(BeforeServerFork::class, function () use ($listener): void {
            $listener()->discardProcessConnections();
        });

        $events->listen(BeforeWorkerStart::class, function () use ($listener): void {
            $listener()->discardProcessConnections();
        });
    }
}
