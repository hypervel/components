<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ActivityLog\Fixtures;

use Hypervel\Database\ConnectionInterface;

use function strtolower;

trait InteractsWithActivityLogDatabases
{
    /**
     * Assert the configured connection reached its declared engine.
     */
    protected function assertActivityLogDatabaseEngine(
        ConnectionInterface $connection,
        string $driver,
    ): void {
        $this->assertSame($driver, $connection->getDriverName());

        $version = (string) $connection->scalar('select version()');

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
        };
    }
}
