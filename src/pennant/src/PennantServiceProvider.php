<?php

declare(strict_types=1);

namespace Hypervel\Pennant;

use Hypervel\Contracts\Redis\RedisUsage;
use Hypervel\Contracts\Redis\ReportsRedisUsage;
use Hypervel\Foundation\Events\PublishingStubs;
use Hypervel\Pennant\Commands\FeatureMakeCommand;
use Hypervel\Pennant\Commands\PurgeCommand;
use Hypervel\Pennant\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Support\ServiceProvider;
use Hypervel\Tenancy\Contracts\TenantCacheInvalidator;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\View\Compilers\BladeCompiler;
use UnitEnum;

use function func_num_args;

class PennantServiceProvider extends ServiceProvider implements ReportsRedisUsage
{
    public function reportRedisUsage(RedisUsage $usage): void
    {
        foreach ($this->app->make(FeatureManager::class)->activeCacheStores() as $store) {
            $usage->cacheStore($store);
        }
    }

    /**
     * Register the package's services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/pennant.php', 'pennant');

        $configureManager = function (FeatureManager $manager): void {
            if (! $this->app->bound(TenancyManager::class)) {
                return;
            }

            $this->app->make(TenancyIntegration::class)->register($manager);
        };

        $this->callAfterResolving(FeatureManager::class, $configureManager);

        if (! $this->app->isBooted()) {
            $ensureConfigured = function () use ($configureManager): void {
                if ($this->app->resolved(FeatureManager::class)) {
                    $configureManager($this->app->make(FeatureManager::class));
                }
            };

            $this->app->registered($ensureConfigured);
            $this->app->booting($ensureConfigured);
        }
    }

    /**
     * Get configuration arrays whose entries should be merged by name.
     */
    protected function mergeableOptions(string $name): array
    {
        return $name === 'pennant' ? ['stores'] : [];
    }

    /**
     * Bootstrap the package's services.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->offerPublishing();

            $this->commands([
                FeatureMakeCommand::class,
                PurgeCommand::class,
            ]);
        }

        $this->callAfterResolving('blade.compiler', function (BladeCompiler $blade): void {
            $blade->if('feature', function (UnitEnum|string $feature, mixed $value = null): bool {
                if (func_num_args() === 2) {
                    return Feature::value($feature) === $value;
                }

                return Feature::active($feature);
            });

            $blade->if('featureany', function (array $features): bool {
                return Feature::someAreActive($features);
            });
        });

        $this->listenForEvents();

        if ($this->app->bound(TenancyManager::class)) {
            $this->app->make(TenancyIntegration::class)->boot();
            $this->app->tag([TenancyIntegration::class], TenantCacheInvalidator::TAG);
        }
    }

    /**
     * Listen for the events relevant to the package.
     */
    protected function listenForEvents(): void
    {
        $this->app->make('events')->listen([
            PublishingStubs::class,
        ], fn (PublishingStubs $event) => $event->add(__DIR__ . '/../stubs/feature.stub', 'feature.stub'));
    }

    /**
     * Register the migrations and publishing for the package.
     */
    protected function offerPublishing(): void
    {
        $this->publishes([
            __DIR__ . '/../config/pennant.php' => config_path('pennant.php'),
        ], 'pennant-config');

        $this->publishesMigrations([
            __DIR__ . '/../database/migrations' => $this->app->databasePath('migrations'),
        ], 'pennant-migrations');
    }
}
