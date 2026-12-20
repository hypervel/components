<?php

declare(strict_types=1);

namespace Hypervel\LaravelBridge;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\LaravelBridge\Queue\QueueBridge;
use Hypervel\Support\ServiceProvider;

class LaravelBridgeServiceProvider extends ServiceProvider
{
    /**
     * Register the Laravel bridge.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/laravel-bridge.php', 'laravel-bridge');

        // Read application overrides after registration, before providers can dispatch jobs in boot().
        $activate = static function (Application $app): void {
            if ($app->make(Repository::class)->boolean('laravel-bridge.queue')) {
                QueueBridge::boot($app);
            }
        };

        if ($this->app->isBooted()) {
            $activate($this->app);
        } else {
            $this->app->booting($activate);
        }
    }

    /**
     * Bootstrap the Laravel bridge.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/laravel-bridge.php' => $this->app->configPath('laravel-bridge.php'),
            ], 'laravel-bridge-config');
        }
    }
}
