<?php

declare(strict_types=1);

namespace Hypervel\Saloon;

use Carbon\CarbonImmutable as BaseCarbonImmutable;
use DateTimeImmutable;
use Hypervel\Cache\CacheManager;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Redis\RedisUsage;
use Hypervel\Contracts\Redis\ReportsRedisUsage;
use Hypervel\Doctor\Support\Configured;
use Hypervel\Http\Client\Factory as HttpFactory;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Saloon\Cache\Data\CachedResponse;
use Hypervel\Saloon\Console\Commands\ListCommand;
use Hypervel\Saloon\Console\Commands\MakeAuthenticator;
use Hypervel\Saloon\Console\Commands\MakeConnector;
use Hypervel\Saloon\Console\Commands\MakePlugin;
use Hypervel\Saloon\Console\Commands\MakeRequest;
use Hypervel\Saloon\Console\Commands\MakeResponse;
use Hypervel\Saloon\Console\Commands\OAuthAccountsTableCommand;
use Hypervel\Saloon\Data\CachedToken;
use Hypervel\Saloon\Http\Auth\AccessTokenAuthenticator;
use Hypervel\Saloon\Http\RequestOptionValidator;
use Hypervel\Saloon\Http\Sender;
use Hypervel\Saloon\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\ServiceProvider;
use Hypervel\Tenancy\TenancyManager;

class SaloonServiceProvider extends ServiceProvider implements ReportsRedisUsage
{
    /**
     * Register the package services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/saloon.php', 'saloon');

        $this->app->singleton('saloon', fn ($app): SaloonManager => new SaloonManager(
            $app->make(Sender::class),
            $app->make(CacheFactory::class),
            $app->make(RateLimiter::class),
            $app->make(ConfigRepository::class),
            $app->make(Dispatcher::class),
        ));

        $this->app->alias('saloon', SaloonManager::class);

        $configured = false;
        $configureTenancy = function () use (&$configured): void {
            if ($configured || ! $this->app->bound(TenancyManager::class)) {
                return;
            }

            $configured = true;
            $integration = $this->app->make(TenancyIntegration::class);
            $integration->register();

            $this->callAfterResolving('saloon', static function (SaloonManager $manager) use ($integration): void {
                $manager->useTenancyIntegration($integration);
            });
        };

        if ($this->app->isBooted()) {
            $configureTenancy();
        } else {
            $this->app->registered($configureTenancy);
            $this->app->booting($configureTenancy);
        }

        // Event fakes replace the dispatcher after the manager may already hold the original.
        $this->app->rebinding('events', function (Container $container, Dispatcher $events): void {
            if ($container->resolved('saloon')) {
                $container->make('saloon')->setEventDispatcher($events);
            }
        });
    }

    /**
     * Bootstrap the package services.
     */
    public function boot(HttpFactory $httpFactory, ConfigRepository $config, CacheManager $cache): void
    {
        $cache->allowSerializableClassesUsing(static fn (): array => [
            CachedResponse::class,
            CachedToken::class,
            AccessTokenAuthenticator::class,
            DateTimeImmutable::class,
            BaseCarbonImmutable::class,
            CarbonImmutable::class,
            ...(OAuthAccounts::cacheEnabled($config) ? [OAuthAccounts::accountModel()] : []),
        ]);

        $connection = $config->string('saloon.connection.name');
        $options = $config->array('saloon.connection.options');

        RequestOptionValidator::validate($options, "HTTP connection [{$connection}]");

        $httpFactory->registerConnection(
            $connection,
            $options,
        );

        $this->registerConsoleResources();

        if ($this->app->bound(TenancyManager::class)) {
            $this->app->make(TenancyIntegration::class)->boot();
        }
    }

    public function reportRedisUsage(RedisUsage $usage): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $configured = $this->app->make(Configured::class);
        $usage->cacheStore($configured->string('saloon.cache.store'));
        $accounts = $configured->string('saloon.oauth_accounts.cache.store');
        $usage->cacheLockStore($configured->string('saloon.oauth_accounts.lock_store') ?? $accounts);
        if (OAuthAccounts::cacheEnabled($config)) {
            $usage->cacheStore($accounts);
        }

        $limiter = $configured->string('saloon.rate_limiter.store');
        if ($limiter !== null && $configured->string("rate-limiter.stores.{$limiter}.driver") === 'redis') {
            $usage->connectionSetting("rate-limiter.stores.{$limiter}.connection");
        }
    }

    /**
     * Register package console resources.
     */
    protected function registerConsoleResources(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([
            ListCommand::class,
            MakeAuthenticator::class,
            MakeConnector::class,
            MakePlugin::class,
            MakeRequest::class,
            MakeResponse::class,
            OAuthAccountsTableCommand::class,
        ]);

        $this->publishes([
            __DIR__ . '/../config/saloon.php' => config_path('saloon.php'),
        ], 'saloon-config');

        $this->publishes([
            __DIR__ . '/../stubs/saloon.authenticator.stub' => base_path('stubs/saloon.authenticator.stub'),
            __DIR__ . '/../stubs/saloon.connector.stub' => base_path('stubs/saloon.connector.stub'),
            __DIR__ . '/../stubs/saloon.oauth-connector.stub' => base_path('stubs/saloon.oauth-connector.stub'),
            __DIR__ . '/../stubs/saloon.plugin.stub' => base_path('stubs/saloon.plugin.stub'),
            __DIR__ . '/../stubs/saloon.request.stub' => base_path('stubs/saloon.request.stub'),
            __DIR__ . '/../stubs/saloon.response.stub' => base_path('stubs/saloon.response.stub'),
        ], 'saloon-stubs');
    }
}
