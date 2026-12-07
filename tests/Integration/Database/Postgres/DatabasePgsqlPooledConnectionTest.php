<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\Postgres;

use Hypervel\Support\Facades\DB;

class DatabasePgsqlPooledConnectionTest extends PostgresTestCase
{
    /**
     * Configure the pooler connection against the isolated test database.
     */
    protected function afterRefreshingDatabase(): void
    {
        $config = DB::connection('pgsql')->getConfig();
        unset($config['name']);
        $config['migrations_connection'] = 'pgsql';
        $config['pool']['testing_enabled'] = true;

        config(['database.connections.pgsql-pooled' => $config]);
    }

    public function testRuntimeSchemaInspectionWorksThroughPooledConnection(): void
    {
        $this->assertIsBool(DB::connection('pgsql-pooled')->getSchemaBuilder()->hasTable('migrations'));
    }
}
