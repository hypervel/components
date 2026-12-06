<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Fixtures;

use Hypervel\Database\ConnectionInterface;

use function strtolower;

trait InteractsWithTenancyDatabases
{
    /**
     * Assert that a connection reached its declared database engine.
     */
    protected function assertTenancyDatabaseEngine(
        ConnectionInterface $connection,
        string $driver,
    ): void {
        $this->assertSame($driver, $connection->getDriverName());

        $version = (string) $connection->scalar(
            $driver === 'sqlite'
                ? 'select sqlite_version()'
                : 'select version()',
        );

        match ($driver) {
            'mysql' => $this->assertStringNotContainsString(
                'mariadb',
                strtolower($version),
            ),
            'mariadb' => $this->assertStringContainsString(
                'mariadb',
                strtolower($version),
            ),
            'pgsql' => $this->assertStringContainsString(
                'postgresql',
                strtolower($version),
            ),
            'sqlite' => $this->assertMatchesRegularExpression(
                '/^\d+\.\d+/',
                $version,
            ),
        };
    }
}
