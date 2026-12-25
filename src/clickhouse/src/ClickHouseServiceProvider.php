<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse;

use Hypervel\ClickHouse\Cli\ConfigurationFactory;
use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\DatabaseCliManager;
use Hypervel\Database\DatabaseManager;
use Hypervel\Support\ServiceProvider;
use SensitiveParameter;

use function dirname;

class ClickHouseServiceProvider extends ServiceProvider
{
    /**
     * Register the facade's manager and default connection configuration.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/clickhouse.php', 'clickhouse');

        $this->app->singleton('clickhouse', fn ($app): ClickHouseManager => new ClickHouseManager(
            $app->make(DatabaseManager::class),
            $app->make(Repository::class),
        ));
        $this->app->alias('clickhouse', ClickHouseManager::class);
    }

    /**
     * Register lazy database connections and native client configuration.
     */
    public function boot(
        DatabaseManager $database,
        DatabaseCliManager $clients,
        ConfigurationUrlParser $urls,
        RequestCompiler $compiler,
        BinaryJsonDecoder $json,
        ValueDecoder $values,
        ConfigurationFactory $clientConfiguration,
    ): void {
        $database->extend('clickhouse', static fn (#[SensitiveParameter] array $config): Connection => new Connection(
            $config,
            new EndpointSelector($config, $urls),
            $compiler,
            $json,
            $values,
        ));
        $clients->extend('clickhouse', $clientConfiguration->make(...));

        if ($this->app->runningInConsole()) {
            $this->publishes([
                dirname(__DIR__) . '/config/clickhouse.php' => $this->app->configPath('clickhouse.php'),
            ], 'clickhouse-config');
        }
    }
}
