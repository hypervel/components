<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse\Cluster;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Process;
use Hypervel\Tests\Integration\ClickHouse\TestCase as BaseTestCase;

use function array_diff;
use function array_values;
use function dirname;
use function explode;
use function trim;

abstract class TestCase extends BaseTestCase
{
    /**
     * Give both nodes the same isolated database without sharing their connections.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        if ($this->clickHouseTestDatabase === null || env('CLICKHOUSE_TEST_CLUSTER_SECONDARY_PORT') === null) {
            return;
        }

        $config = $app->make(Repository::class);

        foreach (['clickhouse', 'clickhouse_bootstrap'] as $name) {
            $configuration = $config->array('database.connections.' . $name);
            $configuration['host'] = env('CLICKHOUSE_TEST_CLUSTER_SECONDARY_HOST', '127.0.0.1');
            $configuration['port'] = (int) env('CLICKHOUSE_TEST_CLUSTER_SECONDARY_PORT');
            unset($configuration['read'], $configuration['write']);

            $config->set('database.connections.' . $name . '_secondary', $configuration);
        }
    }

    /**
     * Prepare both nodes before any native database lifecycle trait runs.
     */
    protected function setUpDatabaseTraits(array $uses): void
    {
        if (env('CLICKHOUSE_TEST_CLUSTER_SECONDARY_PORT') === null) {
            $this->markTestSkipped('Set CLICKHOUSE_TEST_CLUSTER_SECONDARY_PORT to run the ClickHouse cluster tests.');
        }

        $this->prepareClickHouseDatabase();
        $this->runInCoroutine(function (): void {
            $bootstrap = DB::connection('clickhouse_bootstrap_secondary');
            $database = $bootstrap->getQueryGrammar()->wrapIdentifier(config()->string('database.connections.clickhouse_secondary.database'));
            $bootstrap->statement('CREATE DATABASE IF NOT EXISTS ' . $database);
        });

        parent::setUpDatabaseTraits($uses);
    }

    protected function startNode(string $node): void
    {
        // Reuse the host's mounts and port mappings when Compose runs inside the test container.
        $this->compose(['up', '--no-recreate', '--detach', '--wait', '--wait-timeout', '120', $node]);
    }

    /**
     * Control the opted-in disposable topology, or verify its services before a test.
     *
     * @param list<string> $arguments
     */
    protected function compose(array $arguments = [], ?string $input = null): string
    {
        $project = env('CLICKHOUSE_TEST_COMPOSE_PROJECT');

        if ($project === null || $project === '') {
            $this->markTestSkipped('Set CLICKHOUSE_TEST_COMPOSE_PROJECT to allow control of the disposable ClickHouse topology.');
        }

        $output = Process::timeout(150)
            ->input($input)
            ->run([
                'docker', 'compose',
                '--project-name', $project,
                '--file', dirname(__DIR__) . '/Fixtures/compose.yml',
                '--profile', 'cluster',
                ...($arguments === [] ? ['ps', '--services', '--status', 'running'] : $arguments),
            ])
            ->throw()
            ->output();

        if ($arguments === []) {
            // Compose also succeeds for a project with no running containers.
            $this->assertSame([], array_values(array_diff(
                ['clickhouse-1', 'clickhouse-2', 'keeper', 'redpanda'],
                explode("\n", trim($output)),
            )), 'Start all four disposable topology services before running control-dependent tests.');
        }

        return $output;
    }
}
