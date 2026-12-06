<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Database;

use Hypervel\Database\DatabaseManager;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Integration\Tenancy\Fixtures\TenantArchiveRowCodecTestCase;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql', 'sqlite'])]
class TenantArchiveRowCodecDatabaseTest extends TenantArchiveRowCodecTestCase
{
    public function testRowsRoundTripOnTheConfiguredDatabase(): void
    {
        $connection = $this->app->make(DatabaseManager::class)->connection();
        $this->assertArchiveRoundTrip($connection, $connection);
    }
}
