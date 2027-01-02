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
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Core\Events\AfterWorkerStart;
use Hypervel\Core\Events\BeforeServerStart;
use Hypervel\Support\ServiceProvider;

class CacheServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     */
    public function register(): void
    {
        $this->app->singleton('cache', fn ($app) => new CacheManager($app));

        $this->app->singleton('cache.store', fn ($app) => $app->make('cache')->store());

        $this->commands([
            CacheTableCommand::class,
            ClearCommand::class,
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
                'database' => 'cache:prune-db-expired',
                'stale_tags' => 'cache:prune-stale-tags',
            ];

            foreach ($tasks as $task => $command) {
                $key = "cache.pruning.{$task}";

                if (! $config->boolean("{$key}.enabled")) {
                    continue;
                }

                $stores = $this->app->make(CacheManager::class)->pruningStoreNames($task);
                if ($stores !== []) {
                    $schedule->command($command, $stores)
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

        $cache = $this->app->make(CacheManager::class);
        $this->app->booted(fn () => $cache->finalizeSerializableClasses());
    }
}
