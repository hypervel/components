<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\Database\Events\DatabaseBusy;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Str;

use function array_column;
use function array_filter;
use function array_values;
use function json_decode;
use function strtolower;

class DatabaseCommandTest extends TestCase
{
    public function testShowUsesNativePlatformAndTableMetadata(): void
    {
        $connection = ClickHouse::connection();
        $table = 'command_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64) ENGINE = Memory");
            $this->assertSame(0, Artisan::call('db:show', ['--database' => 'clickhouse', '--json' => true, '--types' => true]));
            $data = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('ClickHouse', $data['platform']['name']);
            $this->assertSame('clickhouse', $data['platform']['connection']);
            $this->assertSame($connection->getServerVersion(), $data['platform']['version']);
            $this->assertGreaterThanOrEqual(1, $data['platform']['open_connections']);
            $this->assertArrayNotHasKey('password', $data['platform']['config']);
            $tables = array_values(array_filter($data['tables'], static fn (array $record): bool => $record['table'] === $table));
            $this->assertCount(1, $tables);
            $this->assertSame($connection->getDatabaseName(), $tables[0]['schema']);
            $this->assertSame('Memory', $tables[0]['engine']);
            $this->assertNull($tables[0]['rows']);
            $this->assertSame([], $data['types']);
        } finally {
            $connection->getSchemaBuilder()->dropIfExists($table);
        }
    }

    public function testTableUsesNativeColumnAndIndexMetadata(): void
    {
        $connection = ClickHouse::connection();
        $table = 'table_command_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, label Nullable(String)) ENGINE = MergeTree ORDER BY id");
            $this->assertSame(0, Artisan::call('db:table', ['table' => $table, '--database' => 'clickhouse', '--json' => true]));
            $data = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

            $this->assertSame($table, $data['table']['name']);
            $this->assertSame($connection->getDatabaseName(), $data['table']['schema']);
            $this->assertSame('MergeTree', $data['table']['engine']);
            $this->assertSame(2, $data['table']['columns']);
            $this->assertSame(['id', 'label'], array_column($data['columns'], 'column'));
            $this->assertSame(['UInt64', 'Nullable(String)'], array_column($data['columns'], 'type'));
            $this->assertSame('primary', $data['indexes'][0]['name']);
            $this->assertSame(['id'], $data['indexes'][0]['columns']);
            $this->assertContains('sparse', $data['indexes'][0]['attributes']);
            $this->assertNotContains('unique', $data['indexes'][0]['attributes']);
            $this->assertSame([], $data['foreign_keys']);
        } finally {
            $connection->getSchemaBuilder()->dropIfExists($table);
        }
    }

    public function testMonitorUsesTheNativeHttpConnectionMetricAndDatabaseBusyEvent(): void
    {
        $events = [];
        $this->app->make('events')->listen(DatabaseBusy::class, static function (DatabaseBusy $event) use (&$events): void {
            $events[] = $event;
        });

        $this->assertSame(0, Artisan::call('db:monitor', ['--databases' => 'clickhouse', '--max' => '1']));
        $output = Artisan::output();
        $this->assertStringContainsString('clickhouse', $output);
        $this->assertStringContainsString('ALERT', $output);
        $this->assertCount(1, $events);
        $this->assertSame('clickhouse', $events[0]->connectionName);
        $this->assertGreaterThanOrEqual(1, $events[0]->connections);
    }
}
