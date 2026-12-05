<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Database\Connection;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Database\Export\TenantExportSource;
use Hypervel\Tests\TestCase;
use PDO;

class TenantExportSourceTest extends TestCase
{
    public function testAReplicaCanCatchUpBetweenChunks(): void
    {
        $primary = new PDO('sqlite::memory:');
        $standby = new PDO('sqlite::memory:');
        $primary->exec("create table items as select 'primary' as value");
        $standby->exec("create table items as select 'replica' as value");
        $writer = (new SQLiteConnection($primary))->setReadPdo($standby);
        $replica = new class($standby) extends SQLiteConnection {
            public ?string $applied = null;

            public function hasCommitId(string $value, int $wait = 0): bool
            {
                return $this->applied === $value;
            }
        };
        $source = new TenantExportSource(CarbonImmutable::now(), $writer, $replica, 'committed');
        $fetch = static fn (Connection $connection): mixed => $connection->table('items')->value('value');

        $this->assertSame('primary', $source->read($fetch));
        $replica->applied = 'committed';
        $this->assertSame('replica', $source->read($fetch));
        $this->assertNull($source->read(static fn (Connection $connection) => $connection->table('items')->where('value', 'primary')->value('value')));
        $this->assertSame('primary', (new TenantExportSource(CarbonImmutable::now(), $writer, null, null))->read($fetch));
    }
}
