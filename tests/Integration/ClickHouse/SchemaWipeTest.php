<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Closure;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Exceptions\QueryException;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;

use function array_column;
use function array_filter;
use function array_values;
use function count;
use function strtolower;

class SchemaWipeTest extends TestCase
{
    public function testViewsAndOwnedStorageDropBeforeTheirJoinedAndDictionaryDependencies(): void
    {
        $this->withDatabase(function (Connection $connection): void {
            $schema = $connection->getSchemaBuilder();
            $database = $connection->getDatabaseName();
            $quoted = $connection->getQueryGrammar()->wrapIdentifier($database);
            $connection->unprepared('CREATE TABLE z_source (id UInt64, label String) ENGINE = Memory');
            $connection->unprepared('CREATE TABLE y_joined (id UInt64) ENGINE = Memory');
            $connection->unprepared('CREATE TABLE x_target (id UInt64) ENGINE = Memory');
            $connection->unprepared('CREATE MATERIALIZED VIEW b_owned ENGINE = Memory AS SELECT id FROM z_source');
            $connection->unprepared('CREATE MATERIALIZED VIEW a_joined TO x_target AS SELECT z.id AS id FROM z_source AS z INNER JOIN y_joined AS y ON z.id = y.id');
            $connection->unprepared('CREATE VIEW c_chained AS SELECT id FROM b_owned');
            $connection->unprepared('CREATE VIEW d_membership AS SELECT id FROM z_source WHERE id IN y_joined');
            $connection->unprepared('CREATE DICTIONARY e_dictionary (id UInt64, label String) PRIMARY KEY id SOURCE(CLICKHOUSE(DB '
                . $connection->escape($database) . " TABLE 'z_source' USER " . $connection->escape($connection->getConfig('username'))
                . ' PASSWORD ' . $connection->escape($connection->getConfig('password')) . ')) LAYOUT(HASHED()) LIFETIME(0)');
            $connection->unprepared("CREATE VIEW f_lookup AS SELECT dictGet('{$database}.e_dictionary', 'label', toUInt64(1)) AS label");
            $snapshot = $schema->getSchemaObjects();
            $owned = array_values(array_filter($snapshot, static fn (array $row): bool => $row['name'] === 'b_owned'))[0];
            $this->assertNotSame('', $owned['target_table']);
            $this->assertContains($owned['target_table'], array_column($snapshot, 'name'));
            $this->assertStringNotContainsString(' UUID ', $owned['create_table_query']);
            $this->assertIsArray($schema->getLocalClusters());

            $schema->dropAllViews();
            $this->assertSame(['e_dictionary', 'x_target', 'y_joined', 'z_source'], array_column($schema->getSchemaObjects(), 'name'));
            $this->assertSame('0', $connection->scalar('SELECT count() FROM system.tables WHERE database = ? AND name = ?', [$database, $owned['target_table']], false));
            $schema->dropAllTables();
            $this->assertSame([], $schema->getSchemaObjects());
            $this->assertSame('1', $connection->scalar('SELECT count() FROM system.databases WHERE name = ?', [$database], false));
            $connection->unprepared('CREATE TABLE ' . $quoted . '.`table.with.dots` (id UInt64) ENGINE = Memory');
            $schema->dropAllTables();
            $this->assertSame([], $schema->getSchemaObjects());
        });
    }

    public function testDroppingTablesRetainsViewsAndOwnedInnerStorage(): void
    {
        $this->withDatabase(function (Connection $connection): void {
            $schema = $connection->getSchemaBuilder();
            $connection->unprepared('CREATE MATERIALIZED VIEW retained ENGINE = Memory AS SELECT toUInt64(1) AS id');
            $connection->unprepared('CREATE VIEW plain AS SELECT toUInt64(1) AS id');
            $connection->unprepared('CREATE TABLE disposable (id UInt64) ENGINE = Memory');
            $snapshot = $schema->getSchemaObjects();
            $schema->dropAllTables();
            $remaining = array_column($schema->getSchemaObjects(), 'name');
            $this->assertCount(count($snapshot) - 1, $remaining);
            $this->assertContains('retained', $remaining);
            $this->assertContains('plain', $remaining);
            $this->assertNotContains('disposable', $remaining);
            $schema->dropAllViews();
            $this->assertSame([], $schema->getSchemaObjects());
        });
    }

    public function testRetainedDependentsRemainProtectedByNativeGuards(): void
    {
        $this->withDatabase(function (Connection $connection): void {
            $connection->unprepared('CREATE TABLE source (id UInt64) ENGINE = Memory');
            $connection->unprepared('CREATE VIEW retained AS SELECT id FROM source');

            try {
                $connection->getSchemaBuilder()->dropAllTables();
                $this->fail('The retained view must prevent dropping its source.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('retained', $exception->getMessage());
            }

            $this->assertSame(['retained', 'source'], array_column($connection->getSchemaBuilder()->getSchemaObjects(), 'name'));
            $connection->getSchemaBuilder()->dropAllViews();
            $connection->getSchemaBuilder()->dropAllTables();
        });
    }

    /**
     * Isolate whole-database wipes from other tests and prove unrelated databases survive.
     *
     * @param Closure(Connection): void $callback
     */
    protected function withDatabase(Closure $callback): void
    {
        $bootstrap = ClickHouse::connection();
        $database = 'wipe_' . strtolower(Str::random(20));
        $bootstrap->getSchemaBuilder()->createDatabase($database);
        $configuration = config()->array('database.connections.clickhouse');
        $configuration['database'] = $database;
        $configuration['prefix'] = 'unused_prefix_';
        $configuration['settings'] = ['check_referential_table_dependencies' => 1];
        config(['database.connections.wipe_fixture' => $configuration]);

        try {
            $callback(ClickHouse::connection('wipe_fixture'));
            $this->assertNotSame($database, $bootstrap->getDatabaseName());
            $this->assertSame('1', $bootstrap->scalar('SELECT count() FROM system.databases WHERE name = ?', [$bootstrap->getDatabaseName()], false));
        } finally {
            DB::purge('wipe_fixture');
            $bootstrap->getSchemaBuilder()->dropDatabaseIfExists($database);
        }
    }
}
