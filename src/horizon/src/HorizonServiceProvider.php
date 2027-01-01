<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Contracts\Redis\RedisUsage;
use Hypervel\Contracts\Redis\ReportsRedisUsage;
use Hypervel\Horizon\Connectors\RedisConnector;
use Hypervel\Horizon\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Queue\QueueManager;
use Hypervel\Sentinel\Http\Middleware\SentinelMiddleware;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\ServiceProvider;
use Hypervel\Tenancy\TenancyManager;

use function define;
use function defined;
use function realpath;

class HorizonServiceProvider extends ServiceProvider implements ReportsRedisUsage
{
    use EventMap;
    use ServiceBindings;

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $config = $this->app->make('config');

        Route::middlewareGroup('horizon', [
            SentinelMiddleware::class . ':horizon',
            ...$config->array('horizon.middleware'),
        ]);

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule) use ($config): void {
            if ($config->boolean('horizon.metrics.snapshots.enabled', true)) {
                $schedule->command('horizon:snapshot')
                    ->cron($config->string('horizon.metrics.snapshots.schedule', Console\SnapshotCommand::DEFAULT_SCHEDULE))
                    ->runInBackground();
            }
        });

        $this->normalizeConfig();
        $this->registerEvents();
        $this->registerRoutes();
        $this->registerResources();
        $this->offerPublishing();
        $this->registerCommands();

        if ($this->app->bound(TenancyManager::class)) {
            $this->app->make(TenancyIntegration::class)->boot();
        }
    }

    /**
     * Normalize the Horizon configuration.
     */
    protected function normalizeConfig(): void
    {
        $this->configureUsing(static function (Repository $config): void {
            if (($name = $config->nullableString('horizon.name')) === null || $name === '') {
                $config->set('horizon.name', $config->string('app.name'));
            }
        });
    }

    /**
     * Register the Horizon job events.
     */
    protected function registerEvents(): void
    {
        $events = $this->app->make(Dispatcher::class);

        foreach ($this->events as $event => $listeners) {
            foreach ($listeners as $listener) {
                $events->listen($event, $listener);
            }
        }
    }

    /**
     * Register the Horizon routes.
     */
    protected function registerRoutes(): void
    {
        $config = $this->app->make('config');

        Route::group([
            'domain' => $config->nullableString('horizon.domain'),
            'prefix' => $config->string('horizon.path'),
            'namespace' => 'Hypervel\Horizon\Http\Controllers',
            'middleware' => 'horizon',
        ], function () {
            $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');
        });
    }

    /**
     * Register the Horizon resources.
     */
    protected function registerResources(): void
    {
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'horizon');
    }

    /**
     * Setup the resource publishing groups for Horizon.
     */
    protected function offerPublishing(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../stubs/HorizonServiceProvider.stub' => app_path('Providers/HorizonServiceProvider.php'),
            ], 'horizon-provider');

            $this->publishes([
                __DIR__ . '/../config/horizon.php' => config_path('horizon.php'),
            ], 'horizon-config');
        }
    }

    /**
     * Register the Horizon Artisan commands.
     */
    protected function registerCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\ClearCommand::class,
                Console\ClearMetricsCommand::class,
                Console\ContinueCommand::class,
                Console\ContinueSupervisorCommand::class,
                Console\ForgetFailedCommand::class,
                Console\HorizonCommand::class,
                Console\InstallCommand::class,
                Console\ListCommand::class,
                Console\ListenCommand::class,
                Console\PauseCommand::class,
                Console\PauseSupervisorCommand::class,
                Console\SupervisorCommand::class,
                Console\SupervisorStatusCommand::class,
                Console\TerminateCommand::class,
                Console\TimeoutCommand::class,
                Console\WorkCommand::class,
            ]);

            $this->reloads('horizon:terminate', 'queue');
        }

        $this->commands([
            Console\SnapshotCommand::class,
            Console\StatusCommand::class,
            Console\SupervisorsCommand::class,
        ]);
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        if (! defined('HORIZON_PATH')) {
            define('HORIZON_PATH', realpath(__DIR__ . '/../'));
        }

        $this->configure();
        $this->registerServices();
        $this->registerQueueConnectors();

        Horizon::registerDevCommands();
    }

    public function reportRedisUsage(RedisUsage $usage): void
    {
        $usage->connection('horizon', 'Horizon', primary: true);
    }

    /**
     * Setup the configuration for Horizon.
     */
    protected function configure(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/horizon.php',
            'horizon'
        );

        $this->configureUsing(static function (Repository $config): void {
            Horizon::use($config->string('horizon.use'));
        });
    }

    /**
     * Register Horizon's services in the container.
     */
    protected function registerServices(): void
    {
        foreach ($this->serviceBindings as $key => $value) {
            $this->app->alias($value, $key);
        }
    }

    /**
     * Register the custom queue connectors for Horizon.
     */
    protected function registerQueueConnectors(): void
    {
        $this->callAfterResolving(QueueManager::class, function (QueueManager $manager) {
            $manager->addConnector('redis', function () {
                /** @var RedisFactory $redis */
                $redis = $this->app->make('redis');

                return new RedisConnector($redis);
            });
        });
    }
}
