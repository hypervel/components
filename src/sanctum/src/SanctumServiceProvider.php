<?php

declare(strict_types=1);

namespace Hypervel\Sanctum;

use Hypervel\Auth\AuthConfig;
use Hypervel\Auth\AuthManager;
use Hypervel\Cache\CacheManager;
use Hypervel\Cache\ModelCacheStoreValidator;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Redis\RedisUsage;
use Hypervel\Contracts\Redis\ReportsRedisUsage;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphPivot;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Doctor\Support\Configured;
use Hypervel\Http\Request;
use Hypervel\Sanctum\Console\Commands\PruneExpired;
use Hypervel\Sanctum\Http\Controllers\CsrfCookieController;
use Hypervel\Sanctum\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Sanctum\Integrations\Tenancy\TenantPersonalAccessToken;
use Hypervel\Session\Middleware\StartSession;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\ServiceProvider;
use Hypervel\Tenancy\TenancyManager;
use InvalidArgumentException;

use function array_filter;
use function array_replace;
use function is_a;
use function is_array;
use function is_string;

class SanctumServiceProvider extends ServiceProvider implements ReportsRedisUsage
{
    /**
     * Register any package services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/sanctum.php',
            'sanctum'
        );

        $selectTenantModel = function (): void {
            if (
                $this->app->bound(TenancyManager::class)
                && Sanctum::personalAccessTokenModel() === PersonalAccessToken::class
            ) {
                Sanctum::usePersonalAccessTokenModel(TenantPersonalAccessToken::class);
            }
        };

        if ($this->app->isBooted()) {
            $selectTenantModel();
        } else {
            $this->app->booting($selectTenantModel);
        }
    }

    /**
     * Bootstrap any package services.
     */
    public function boot(): void
    {
        $cache = $this->app->make(CacheManager::class);
        $config = $this->app->make(ConfigRepository::class);

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule) use ($config): void {
            if ($config->boolean('sanctum.pruning.enabled')) {
                $schedule->command('sanctum:prune-expired', ['--hours' => $config->integer('sanctum.pruning.hours')])
                    ->cron($config->string('sanctum.pruning.schedule'))->onOneServer()->withoutOverlapping()->runInBackground();
            }
        });

        $cache->allowSerializableClassesUsing(function () use ($config): array {
            if (! Sanctum::cacheEnabled($config)) {
                return [];
            }

            $models = [Sanctum::personalAccessTokenModel()];

            foreach ($config->array('auth.guards') as $guard) {
                if (! is_array($guard) || ($guard['driver'] ?? null) !== 'sanctum') {
                    continue;
                }

                $providerName = $guard['provider'] ?? null;

                if (! is_string($providerName)) {
                    continue;
                }

                $provider = AuthConfig::provider($config, $providerName);

                if (($provider['driver'] ?? null) !== 'eloquent') {
                    continue;
                }

                $model = $provider['model'] ?? null;

                if (! is_string($model)
                    || ! is_a($model, Model::class, true)
                    || ! is_a($model, Authenticatable::class, true)) {
                    throw new InvalidArgumentException(
                        "Authentication provider [{$providerName}] model must be an Eloquent authenticatable class.",
                    );
                }

                $models[] = $model;
            }

            return [
                ...$models,
                EloquentCollection::class,
                Pivot::class,
                MorphPivot::class,
            ];
        });

        $this->app->booted(fn () => $this->validateCacheConfiguration($cache, $config));

        if ($this->app->runningInConsole()) {
            $this->registerPublishing();
            $this->registerCommands();
        }

        $this->defineRoutes();
        $this->configureGuard();
        $this->configureMiddleware();

        if ($this->app->bound(TenancyManager::class)) {
            $this->app->make(TenancyIntegration::class)->boot();
        }
    }

    public function reportRedisUsage(RedisUsage $usage): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $configured = $this->app->make(Configured::class);
        if (Sanctum::cacheEnabled($config)) {
            $usage->cacheStore($configured->string('sanctum.cache.store'));
        }
    }

    /**
     * Validate the configured token cache.
     */
    private function validateCacheConfiguration(CacheManager $cache, ConfigRepository $config): void
    {
        if (! Sanctum::cacheEnabled($config)) {
            return;
        }

        $store = $config->nullableString('sanctum.cache.store', null);
        $config->string('sanctum.cache.prefix', Sanctum::DEFAULT_CACHE_PREFIX);

        $ttl = $config->integer('sanctum.cache.ttl', Sanctum::DEFAULT_CACHE_TTL);

        if ($ttl <= 0) {
            throw new InvalidArgumentException('Sanctum cache TTL must be a positive integer.');
        }

        $interval = $config->integer(
            'sanctum.cache.last_used_at_update_interval',
            Sanctum::DEFAULT_LAST_USED_AT_UPDATE_INTERVAL,
        );

        if ($interval < 0) {
            throw new InvalidArgumentException(
                'Sanctum cache last_used_at_update_interval must be a non-negative integer.'
            );
        }

        $this->app->make(ModelCacheStoreValidator::class)->validate(
            $cache->store($store),
            'Sanctum token cache',
        );
    }

    /**
     * Define the Sanctum routes.
     */
    protected function defineRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        $config = $this->app->make(ConfigRepository::class);

        if (! $config->boolean('sanctum.routes')) {
            return;
        }

        $prefix = $config->string('sanctum.prefix');
        $middleware = $this->app->bound(TenancyManager::class)
            ? ['web', 'tenancy.resolve-domain:optional', 'tenancy.session']
            : ['web'];

        Route::group(['prefix' => $prefix], function () use ($middleware): void {
            Route::get('/csrf-cookie', [CsrfCookieController::class, 'show'])
                ->middleware($middleware)
                ->name('sanctum.csrf-cookie');
        });
    }

    /**
     * Configure the Sanctum authentication guard.
     */
    protected function configureGuard(): void
    {
        $this->callAfterResolving(AuthManager::class, function (AuthManager $authManager): void {
            // AuthManager rebinds custom creators to itself, so keep the
            // protected provider extension point behind its original scope.
            $createGuard = fn (Container $app, string $name, array $config): SanctumGuard => $this->createGuard(
                $authManager,
                $app,
                $name,
                $config,
            );

            $authManager->extend(
                'sanctum',
                static fn (Container $app, string $name, array $config): SanctumGuard => $createGuard($app, $name, $config),
            );
        });
    }

    /**
     * Create a new Sanctum guard instance.
     *
     * @param array<string, mixed> $config
     */
    protected function createGuard(
        AuthManager $authManager,
        Container $app,
        string $name,
        array $config,
    ): SanctumGuard {
        $sessionGuards = $config['session_guards'] ?? null;
        $isSessionGuardName = static fn (mixed $guard): bool => is_string($guard) && $guard !== '';

        if (! is_array($sessionGuards) || array_filter($sessionGuards, $isSessionGuardName) !== $sessionGuards) {
            throw new InvalidArgumentException(
                "Auth guard [{$name}] uses the sanctum driver but does not declare a valid session guards list. "
                . "Set auth.guards.{$name}.session_guards to an array of session guard names, or [] to disable stateful session authentication."
            );
        }

        return new SanctumGuard(
            name: $name,
            provider: $authManager->createUserProvider($config['provider']) ?? throw new InvalidArgumentException("Authentication user provider [{$config['provider']}] is not defined."),
            app: $app,
            sessionGuards: $sessionGuards,
            events: $app->bound('events') ? $app->make('events') : null,
            expiration: $app->make('config')->nullableInteger('sanctum.expiration'),
            trackLastUsedAt: $app->make('config')->boolean('sanctum.last_used_at'),
        );
    }

    /**
     * Configure Sanctum's middleware behavior.
     */
    protected function configureMiddleware(): void
    {
        // Middleware::statefulApi() owns priority configuration before the HTTP kernel is built.
        StartSession::configureSessionCookieUsing(function (Request $request, array $cookie): array {
            if (! $request->attributes->get('sanctum')) {
                return $cookie;
            }

            return array_replace($cookie, [
                'http_only' => true,
                'same_site' => 'lax',
            ]);
        });
    }

    /**
     * Register the package's publishable resources.
     */
    protected function registerPublishing(): void
    {
        $this->publishes([
            __DIR__ . '/../config/sanctum.php' => config_path('sanctum.php'),
        ], 'sanctum-config');

        $this->publishesMigrations([
            __DIR__ . '/../database/migrations' => database_path('migrations'),
        ], 'sanctum-migrations');
    }

    /**
     * Register the console commands for the package.
     */
    protected function registerCommands(): void
    {
        $this->commands([
            PruneExpired::class,
        ]);
    }
}
