<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\ClickHouseServiceProvider;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Testbench\TestCase as BaseTestCase;
use Hypervel\Tests\Integration\ClickHouse\Concerns\InteractsWithClickHouse;

abstract class TestCase extends BaseTestCase
{
    use InteractsWithClickHouse;

    /**
     * Register the package through its normal database extension.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [ClickHouseServiceProvider::class];
    }

    /**
     * Use ClickHouse as the default database with independent bootstrap access.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('database.default', 'clickhouse');
        $this->configureClickHouse($app);
    }

    /**
     * Prepare the service before native traits attempt migration or truncation.
     */
    protected function setUpDatabaseTraits(array $uses): void
    {
        $this->prepareClickHouseDatabase();

        parent::setUpDatabaseTraits($uses);
    }

    /**
     * Reuse service preparation instead of probing the same worker database again.
     */
    protected function ensureParallelDatabaseExists(): void
    {
        if ($this->app->make('config')->string('database.default') === 'clickhouse') {
            $this->prepareClickHouseDatabase();

            return;
        }

        parent::ensureParallelDatabaseExists();
    }
}
