<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse\Fixtures;

use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Seeder;

class NativeRecordSeeder extends Seeder
{
    /**
     * Seed the native connection independently of the default ledger connection.
     */
    public function run(DatabaseManager $database): void
    {
        $database->connection('clickhouse')->table('native_records')->insert(['id' => 1, 'label' => 'seeded']);
    }
}
