<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Cache\Console\CacheTableCommand;
use Hypervel\Cache\Console\ClearCommand;
use Hypervel\Cache\Console\ForgetCommand;
use Hypervel\Cache\Console\PruneDbExpiredCommand;
use Hypervel\Cache\Console\PruneStaleTagsCommand;
use Hypervel\Cache\Listeners\CreateSwooleTable;
use Hypervel\Cache\Listeners\RegisterSwooleMaintenanceTimers;
use Hypervel\Cache\Redis\Console\BenchmarkCommand;
use Hypervel\Cache\Redis\Console\DoctorCommand;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Core\Events\AfterWorkerStart;
use Hypervel\Core\Events\BeforeServerStart;
use Hypervel\ServerProcess\Events\BeforeProcessHandle;
use Hypervel\Support\ServiceProvider;

use function array_unique;
use function array_values;

class CacheServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     */
    public function register(): void
    {
        $this->app->singleton('cache', fn ($app) => new CacheManager($app));

        $this->app->singleton('cache.store', fn ($app) => $app->make('cache')->driver());

        $this->commands([
            BenchmarkCommand::class,
            CacheTableCommand::class,
            ClearCommand::class,
            DoctorCommand::class,
            ForgetCommand::class,
            PruneDbExpiredCommand::class,
            PruneStaleTagsCommand::class,
        ]);
    }

    /**
     * Bootstrap the service provider.
     */
    public function boot(): void
    {
        $config = $this->app->make('config');

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) use ($config): void {
            $tasks = [
                'database' => ['database', 'cache:prune-db-expired'],
                'stale_tags' => ['redis', 'cache:prune-stale-tags'],
            ];

            foreach ($tasks as $task => [$driver, $command]) {
                $key = "cache.pruning.{$task}";

                if (! $config->boolean("{$key}.enabled")) {
                    continue;
                }

                $stores = $config->nullableArray("{$key}.stores")
                    ?? $this->app->make('cache')->getDefaultStoreNamesForDriver($driver);

                if ($stores !== []) {
                    $schedule->command($command, array_values(array_unique($stores)))
                        ->cron($config->string("{$key}.schedule"))->onOneServer()->withoutOverlapping()->runInBackground();
                }
            }
        });

        $events = $this->app->make('events');

        $events->listen(BeforeServerStart::class, function (BeforeServerStart $event): void {
            $this->app->make(CreateSwooleTable::class)->handle($event);
        });

        $events->listen(AfterWorkerStart::class, function (AfterWorkerStart $event): void {
            $this->app->make(RegisterSwooleMaintenanceTimers::class)->handle($event);
        });

        if ($this->app->runningInConsole()) {
            $cache = $this->app->make(CacheManager::class);

            $this->app->booted(
                fn () => $cache->finalizeSerializableClasses(),
            );

            return;
        }

        $events->listen([AfterWorkerStart::class, BeforeProcessHandle::class], function (): void {
            $this->app->make(CacheManager::class)->finalizeSerializableClasses();
        });
    }
}
