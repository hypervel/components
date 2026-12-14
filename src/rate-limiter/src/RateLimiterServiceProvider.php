<?php

declare(strict_types=1);

namespace Hypervel\RateLimiter;

use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Core\Events\AfterWorkerStart;
use Hypervel\Core\Events\BeforeServerStart;
use Hypervel\RateLimiter\Console\PruneCommand;
use Hypervel\RateLimiter\Console\RateLimiterTableCommand;
use Hypervel\RateLimiter\Listeners\InitializeSwooleTables;
use Hypervel\RateLimiter\Listeners\RegisterPruneTimer;
use Hypervel\Support\ServiceProvider;

use function array_unique;
use function array_values;

class RateLimiterServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     */
    public function register(): void
    {
        $this->commands([
            PruneCommand::class,
            RateLimiterTableCommand::class,
        ]);
    }

    /**
     * Bootstrap the service provider.
     */
    public function boot(): void
    {
        $config = $this->app->make('config');

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule) use ($config): void {
            if (! $config->boolean('rate-limiter.pruning.enabled')) {
                return;
            }

            $stores = $config->nullableArray('rate-limiter.pruning.stores');

            if ($stores === null) {
                $name = $config->string('rate-limiter.default');
                $stores = $config->string("rate-limiter.stores.{$name}.driver") === 'database' ? [$name] : [];
            }

            if ($stores !== []) {
                $schedule->command('rate-limiter:prune', array_values(array_unique($stores)))
                    ->cron($config->string('rate-limiter.pruning.schedule'))->onOneServer()->withoutOverlapping()->runInBackground();
            }
        });

        $events = $this->app->make('events');

        $events->listen(BeforeServerStart::class, function (BeforeServerStart $event): void {
            $this->app->make(InitializeSwooleTables::class)->handle($event);
        });

        $events->listen(AfterWorkerStart::class, function (AfterWorkerStart $event): void {
            $this->app->make(RegisterPruneTimer::class)->handle($event);
        });
    }
}
