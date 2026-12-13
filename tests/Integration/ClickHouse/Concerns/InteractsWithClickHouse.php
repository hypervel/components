<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse\Concerns;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Support\Facades\DB;
use InvalidArgumentException;

use function array_is_list;
use function array_key_exists;
use function explode;
use function is_array;

trait InteractsWithClickHouse
{
    protected ?string $clickHouseTestDatabase = null;

    protected bool $clickHousePrepared = false;

    /**
     * Configure bootstrap and isolated test connections before providers boot.
     */
    protected function configureClickHouse(Application $app): void
    {
        if (env('CLICKHOUSE_URL') === null && env('CLICKHOUSE_HOSTS') === null) {
            return;
        }

        $configuration = $app->make(ConfigurationUrlParser::class)->parseConfiguration([
            'driver' => 'clickhouse',
            'url' => env('CLICKHOUSE_URL'),
            'host' => explode(',', (string) env('CLICKHOUSE_HOSTS', '127.0.0.1')),
            'port' => (int) env('CLICKHOUSE_PORT', 8123),
            'database' => env('CLICKHOUSE_DATABASE', 'default'),
            'username' => env('CLICKHOUSE_USERNAME', 'default'),
            'password' => env('CLICKHOUSE_PASSWORD', ''),
            'secure' => (bool) env('CLICKHOUSE_SECURE', false),
            'timezone' => env('CLICKHOUSE_TIMEZONE', 'UTC'),
            'connect_timeout' => 5.0,
            'timeout' => 30.0,
            'tls' => [
                'verify_peer' => (bool) env('CLICKHOUSE_TLS_VERIFY_PEER', true),
                'verify_host' => (bool) env('CLICKHOUSE_TLS_VERIFY_HOST', true),
                'ca_file' => env('CLICKHOUSE_TLS_CA_FILE'),
                'certificate' => env('CLICKHOUSE_TLS_CERTIFICATE'),
                'private_key' => env('CLICKHOUSE_TLS_PRIVATE_KEY'),
                'passphrase' => env('CLICKHOUSE_TLS_PASSPHRASE'),
            ],
        ]);

        if ($configuration['driver'] !== 'clickhouse') {
            throw new InvalidArgumentException('CLICKHOUSE_URL must select the clickhouse driver.');
        }

        foreach (['read', 'write'] as $role) {
            $endpoints = $configuration[$role] ?? [];

            if (! is_array($endpoints)) {
                throw new InvalidArgumentException("ClickHouse test {$role} configuration must contain endpoint option arrays.");
            }

            foreach (array_is_list($endpoints) ? $endpoints : [$endpoints] as $endpoint) {
                if (! is_array($endpoint)
                    || array_key_exists('database', $endpoint)
                    || array_key_exists('url', $endpoint)) {
                    throw new InvalidArgumentException("ClickHouse test {$role} endpoints must be option arrays without database or url overrides.");
                }
            }
        }

        $config = $app->make('config');
        $config->set('database.connections.clickhouse_bootstrap', $configuration);
        $this->clickHouseTestDatabase = env('CLICKHOUSE_TEST_DATABASE', 'hypervel_test');
        $configuration['database'] = $this->clickHouseTestDatabase;

        if ($config->string('database.default') !== 'clickhouse'
            && empty($_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES'])
            && ($token = env('TEST_TOKEN')) !== null) {
            $configuration['database'] = $this->parallelTestDatabase($configuration['database'], (string) $token);
        }

        $config->set('database.connections.clickhouse', $configuration);

        if ($config->string('database.default') === 'clickhouse') {
            $this->configureParallelDatabaseName($app);
        }
    }

    /**
     * Prepare the service before native migration and reset traits run.
     */
    protected function prepareClickHouseDatabase(): void
    {
        if ($this->clickHousePrepared) {
            return;
        }

        if ($this->clickHouseTestDatabase === null) {
            $this->markTestSkipped('Set CLICKHOUSE_URL or CLICKHOUSE_HOSTS to run ClickHouse integration tests.');
        }

        $this->runInCoroutine(function (): void {
            $bootstrap = DB::connection('clickhouse_bootstrap');
            $grammar = $bootstrap->getQueryGrammar();
            $database = config()->string('database.connections.clickhouse.database');
            $bootstrap->statement('create database if not exists ' . $grammar->wrapIdentifier($database));
        });

        $this->clickHousePrepared = true;
    }

    /**
     * Reuse preparation when reached through the ordinary service-trait lifecycle.
     */
    protected function setUpInteractsWithClickHouse(): void
    {
        $this->prepareClickHouseDatabase();
    }
}
