<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\CrossDatabase;

use Hypervel\Database\DatabaseManager;
use Hypervel\Testbench\Foundation\Env;
use Hypervel\Tests\Integration\Tenancy\Fixtures\TenantArchiveRowCodecTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class TenantArchiveRoundTripTest extends TenantArchiveRowCodecTestCase
{
    #[DataProvider('databasePairs')]
    public function testRowsRoundTripAcrossDatabases(string $source, string $destination): void
    {
        foreach (['MYSQL_HOST', 'MARIADB_HOST', 'POSTGRES_HOST'] as $host) {
            if (! Env::has($host)) {
                $this->markTestSkipped('The archive matrix requires MYSQL_HOST, MARIADB_HOST and POSTGRES_HOST.');
            }
        }

        $database = $this->app->make(DatabaseManager::class);
        $this->assertArchiveRoundTrip(
            $database->connection($source === 'sqlite' ? 'testing' : $source),
            $database->connection($destination === 'sqlite' ? 'testing' : $destination),
        );
    }

    /**
     * Provide every supported source and destination pairing.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function databasePairs(): iterable
    {
        $drivers = ['mysql', 'mariadb', 'pgsql', 'sqlite'];

        foreach ($drivers as $source) {
            foreach ($drivers as $destination) {
                yield "{$source} to {$destination}" => [$source, $destination];
            }
        }
    }
}
