<?php

declare(strict_types=1);

namespace Hypervel\Telescope;

use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Redis\RedisUsage;
use Hypervel\Contracts\Redis\ReportsRedisUsage;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Doctor\Support\Configured;
use Hypervel\Sentinel\Http\Middleware\SentinelMiddleware;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\ServiceProvider;
use Hypervel\Telescope\Contracts\ClearableRepository;
use Hypervel\Telescope\Contracts\EntriesRepository;
use Hypervel\Telescope\Contracts\PrunableRepository;
use Hypervel\Telescope\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Telescope\Storage\DatabaseEntriesRepository;
use Hypervel\Telescope\Watchers\RedisWatcher;
use Hypervel\Tenancy\TenancyManager;

use function is_array;
use function method_exists;
use function ucfirst;

class TelescopeServiceProvider extends ServiceProvider implements ReportsRedisUsage
{
    public function reportRedisUsage(RedisUsage $usage): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $configured = $this->app->make(Configured::class);
        if ($config->boolean('telescope.enabled')) {
            $usage->queueConnection($configured->string('telescope.queue.connection'));
        }
    }

    /**
     * Bootstrap any package services.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->registerCommands();
            $this->registerPublishing();
        }

        if ($this->app->bound(TenancyManager::class)) {
            $this->app->make(TenancyIntegration::class)->boot();
        }

        if (! config()->boolean('telescope.enabled')) {
            return;
        }

        $config = $this->app->make('config');

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) use ($config): void {
            if ($config->boolean('telescope.pruning.enabled') && $this->app->bound(PrunableRepository::class)) {
                $options = ['--hours' => $config->integer('telescope.pruning.hours')];

                if ($config->boolean('telescope.pruning.keep_exceptions')) {
                    $options[] = '--keep-exceptions';
                }

                $schedule->command('telescope:prune', $options)
                    ->cron($config->string('telescope.pruning.schedule'))->onOneServer()->withoutOverlapping()->runInBackground();
            }
        });

        Route::middlewareGroup('telescope', [
            SentinelMiddleware::class . ':telescope',
            ...config()->array('telescope.middleware'),
        ]);

        $this->registerRoutes();
        $this->registerResources();

        Telescope::start($this->app);
        Telescope::listenForStorageOpportunities($this->app);
        Coroutine::afterCreated(static function (): void {
            $detached = CoroutineContext::has(Coroutine::DETACHED_CONTEXT_KEY);
            $keys = [
                Telescope::SHOULD_RECORD_CONTEXT_KEY => false,
                Telescope::BATCH_ID_CONTEXT_KEY => null,
            ];
            foreach ($keys as $key => $default) {
                // Keep explicit snapshots; detachment only prevents parent fallback.
                if (CoroutineContext::has($key)) {
                    continue;
                }

                CoroutineContext::set($key, $detached
                    ? $default
                    : CoroutineContext::get($key, $default, Coroutine::parentId()));
            }
        });
    }

    /**
     * Register the package routes.
     */
    protected function registerRoutes(): void
    {
        Route::domain(config()->nullableString('telescope.domain'))
            ->middleware('telescope')
            ->prefix(config()->string('telescope.path'))
            ->namespace('Hypervel\Telescope\Http\Controllers')
            ->group(__DIR__ . '/../routes/web.php');
    }

    /**
     * Register the Telescope resources.
     */
    protected function registerResources(): void
    {
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'telescope');
    }

    /**
     * Register the package's publishable resources.
     */
    protected function registerPublishing(): void
    {
        $this->publishesMigrations([
            __DIR__ . '/../database/migrations' => database_path('migrations'),
        ], 'telescope-migrations');

        $this->publishes([
            __DIR__ . '/../config/telescope.php' => config_path('telescope.php'),
        ], 'telescope-config');

        $this->publishes([
            __DIR__ . '/../stubs/TelescopeServiceProvider.stub' => app_path('Providers/TelescopeServiceProvider.php'),
        ], 'telescope-provider');
    }

    /**
     * Register the package's commands.
     */
    protected function registerCommands(): void
    {
        $this->commands([
            Console\ClearCommand::class,
            Console\InstallCommand::class,
            Console\ListCommand::class,
            Console\PauseCommand::class,
            Console\PruneCommand::class,
            Console\PublishCommand::class,
            Console\ResumeCommand::class,
            Console\ShowCommand::class,
        ]);
    }

    /**
     * Register any package services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/telescope.php',
            'telescope'
        );

        $this->registerPrePackageUninstallListener();
        $this->registerStorageDriver();

        if (! config()->boolean('telescope.enabled')) {
            return;
        }

        $this->registerRedisEvents();
    }

    /**
     * Register the Redis events if the watcher is enabled.
     */
    protected function registerRedisEvents(): void
    {
        if (! $this->watcherIsEnabled(RedisWatcher::class)) {
            return;
        }

        RedisWatcher::enableRedisEvents($this->app);
    }

    /**
     * Determine if the given watcher is enabled.
     */
    protected function watcherIsEnabled(string $watcher): bool
    {
        // @phpstan-ignore hypervel.untypedConfigRead (Watcher definitions accept a boolean or an array of options.)
        $config = config('telescope.watchers.' . $watcher, false);

        return (bool) $config && (! is_array($config) || ($config['enabled'] ?? true));
    }

    /**
     * Register the package storage driver.
     */
    protected function registerStorageDriver(): void
    {
        $driver = config()->string('telescope.driver');

        if (method_exists($this, $method = 'register' . ucfirst($driver) . 'Driver')) {
            $this->{$method}();
        }
    }

    /**
     * Register the package database storage driver.
     */
    protected function registerDatabaseDriver(): void
    {
        $config = $this->app->make(ConfigRepository::class);

        $this->app->singleton(
            EntriesRepository::class,
            DatabaseEntriesRepository::class
        );

        $this->app->singleton(
            ClearableRepository::class,
            DatabaseEntriesRepository::class
        );

        $this->app->singleton(
            PrunableRepository::class,
            DatabaseEntriesRepository::class
        );

        $this->app->when(DatabaseEntriesRepository::class)
            ->needs('$connection')
            ->give(fn () => $config->string('telescope.storage.database.connection'));

        $this->app->when(DatabaseEntriesRepository::class)
            ->needs('$chunkSize')
            ->give(fn () => $config->integer(
                'telescope.storage.database.chunk',
                DatabaseEntriesRepository::DEFAULT_CHUNK_SIZE,
            ));
    }

    /**
     * Register a pre-package uninstallation listener.
     */
    protected function registerPrePackageUninstallListener(): void
    {
        $this->app->make(Dispatcher::class)->listen('composer_package.hypervel/telescope:pre_uninstall', function (): void {
            ServiceProvider::removeProviderFromBootstrapFile(
                $this->app->getNamespace() . 'Providers\TelescopeServiceProvider',
                $this->app->getBootstrapProvidersPath(),
            );
        });
    }
}
