<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Schema\SchemaState;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\ParallelTesting;
use Hypervel\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

use function strpos;
use function strtolower;

class SchemaStateTest extends TestCase
{
    protected string $directory;

    /**
     * Isolate dump files from other parallel workers.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = ParallelTesting::tempDir('ClickHouseSchemaStateTest');
        $files = new Filesystem;
        $files->deleteDirectory($this->directory);
        $files->makeDirectory($this->directory, 0755, true);
    }

    /**
     * Remove files even when a native assertion fails.
     */
    protected function tearDown(): void
    {
        try {
            if (isset($this->directory)) {
                (new Filesystem)->deleteDirectory($this->directory);
            }
        } finally {
            parent::tearDown();
        }
    }

    #[DataProvider('destinationNames')]
    public function testDumpRestoresViewsDictionarySourcesAndMigrationRecordsIntoAnotherDatabase(string $suffix, bool $tableReads): void
    {
        $bootstrap = ClickHouse::connection();
        $sourceName = 'dump_source_' . strtolower(Str::random(16));
        $bootstrap->getSchemaBuilder()->createDatabase($sourceName);
        $this->beforeApplicationDestroyed(fn () => $this->runInCoroutine(function () use ($bootstrap, $sourceName): void {
            DB::purge('dump_source');
            $bootstrap->getSchemaBuilder()->dropDatabaseIfExists($sourceName);
        }));
        $configuration = config('database.connections.clickhouse');
        $configuration['database'] = $sourceName;
        config(['database.connections.dump_source' => $configuration]);
        $source = ClickHouse::connection('dump_source');
        $database = $source->getDatabaseName();
        $source->unprepared('CREATE TABLE source (id UInt64, label String) ENGINE=Memory');
        $source->unprepared("INSERT INTO source VALUES (1, 'original')");
        $source->unprepared("CREATE VIEW reader AS SELECT {$database}.source.id, label FROM {$database}.source");
        $source->unprepared('CREATE VIEW parameterized AS SELECT id FROM ' . $database . '.source WHERE id = {id:UInt64}');
        $source->unprepared('CREATE TABLE exact_defaults (wide UInt64 DEFAULT 18446744073709551615, fraction Float64 DEFAULT 0.12345678901234566) ENGINE=Memory');
        $source->unprepared('CREATE TABLE migrations (migration String, batch UInt64) ENGINE=MergeTree ORDER BY (batch, migration)');
        $source->unprepared('INSERT INTO migrations VALUES (' . $source->escape("create_quoted'table;with?parameter") . ', 1)');
        $credentials = ' USER ' . $source->escape($source->getConfig('username')) . ' PASSWORD ' . $source->escape($source->getConfig('password'));
        $source->unprepared('CREATE DICTIONARY table_lookup (id UInt64, label String) PRIMARY KEY id SOURCE(CLICKHOUSE(DB '
            . $source->escape($database) . " TABLE 'source'" . $credentials
            . ' WHERE ' . $source->escape("id IN (SELECT id FROM {$database}.source)")
            . ' INVALIDATE_QUERY ' . $source->escape("SELECT count() FROM {$database}.source") . ')) LAYOUT(HASHED()) LIFETIME(0)');
        $source->unprepared('CREATE DICTIONARY query_lookup (id UInt64, label String) PRIMARY KEY id SOURCE(CLICKHOUSE(QUERY '
            . $source->escape("SELECT id, label FROM {$database}.source WHERE {condition}") . $credentials . ')) LAYOUT(HASHED()) LIFETIME(0)');
        $targetName = 'dump_' . strtolower(Str::random(12)) . $suffix;
        $schema = $source->getSchemaBuilder();
        $schema->createDatabase($targetName);
        $configuration = config('database.connections.clickhouse');
        $configuration['database'] = $targetName;
        config(['database.connections.dump_target' => $configuration]);
        $files = new Filesystem;
        $path = $this->directory . '/schema.sql';

        try {
            (new SchemaState($source, $files))->dump($source, $path);
            $first = $files->get($path);
            $this->assertStringStartsWith('-- Hypervel ClickHouse database-neutral schema', $first);
            $this->assertStringContainsString('{condition}', $first);
            $this->assertStringNotContainsString($database, $first);
            (new SchemaState($source, $files))->dump($source, $path);
            $this->assertSame($first, $files->get($path));
            $target = ClickHouse::connection('dump_target');
            (new SchemaState($target, $files))->load($path);
            $target->unprepared("INSERT INTO source VALUES (1, 'restored')");
            $this->assertSame('restored', $target->scalar('SELECT label FROM reader', [], false));
            $this->assertSame('original', $source->scalar('SELECT label FROM reader', [], false));
            $this->assertSame('1', $target->scalar('SELECT id FROM parameterized(id = 1)', [], false));
            $this->assertSame([], $target->select('SELECT id FROM parameterized(id = 2)', [], false));
            $target->unprepared('INSERT INTO exact_defaults FORMAT JSONEachRow {}');
            $defaults = $target->selectOne('SELECT wide, fraction FROM exact_defaults', [], false);
            $this->assertSame('18446744073709551615', $defaults->wide);
            $this->assertSame(0.12345678901234566, $defaults->fraction);

            foreach (['table_lookup', 'query_lookup'] as $dictionary) {
                // Native dictGet name resolution rejects dotted database names; table reads still load the restored source.
                $label = $tableReads
                    ? $target->scalar('SELECT label FROM ' . $target->getQueryGrammar()->wrapIdentifier($dictionary) . ' WHERE id = 1', [], false)
                    : $target->scalar("SELECT dictGet(?, 'label', toUInt64(1))", [$dictionary], false);
                $this->assertSame('restored', $label);
            }

            $this->assertEquals($source->select('SELECT * FROM migrations', [], false), $target->select('SELECT * FROM migrations', [], false));
            (new SchemaState($source, $files))->withMigrationTable(null)->dump($source, $path);
            $this->assertStringNotContainsString('insert into', $files->get($path));
            $this->assertStringContainsString('migrations', $files->get($path));
        } finally {
            DB::purge('dump_target');
            $schema->dropDatabaseIfExists($targetName);
            $files->delete($path);
        }
    }

    /**
     * Cover ordinary dictionary lookups and quoted database identifiers independently.
     */
    public static function destinationNames(): iterable
    {
        yield 'ordinary name and dictGet' => ['', false];
        yield 'quoted name and dictionary table' => [".`'\\ target", true];
    }

    public function testDictionaryNestedDependenciesPrecedeDefaultsThatLoadThemDuringRestore(): void
    {
        $bootstrap = ClickHouse::connection();
        $sourceName = 'dump_order_source_' . strtolower(Str::random(16));
        $targetName = 'dump_order_target_' . strtolower(Str::random(16));
        $schema = $bootstrap->getSchemaBuilder();
        $schema->createDatabase($sourceName);
        $this->beforeApplicationDestroyed(fn () => $this->runInCoroutine(function () use ($schema, $sourceName, $targetName): void {
            DB::purge('dump_order_source');
            DB::purge('dump_order_target');
            $schema->dropDatabaseIfExists($targetName);
            $schema->dropDatabaseIfExists($sourceName);
        }));
        $configuration = config('database.connections.clickhouse');
        config([
            'database.connections.dump_order_source' => [...$configuration, 'database' => $sourceName],
            'database.connections.dump_order_target' => [...$configuration, 'database' => $targetName],
        ]);
        $source = ClickHouse::connection('dump_order_source');
        $source->unprepared('CREATE TABLE source (id UInt64, label String) ENGINE=Memory');
        $source->unprepared('CREATE TABLE z_filter (id UInt64) ENGINE=Memory');
        $source->unprepared('CREATE TABLE z_invalidation (id UInt64) ENGINE=Memory');
        $source->unprepared("INSERT INTO source VALUES (1, 'original')");
        $source->unprepared('INSERT INTO z_filter VALUES (1)');
        $credentials = ' USER ' . $source->escape($source->getConfig('username')) . ' PASSWORD ' . $source->escape($source->getConfig('password'));
        $source->unprepared('CREATE DICTIONARY a_lookup (id UInt64, label String) PRIMARY KEY id SOURCE(CLICKHOUSE(DB '
            . $source->escape($sourceName) . " TABLE 'source'" . $credentials
            . ' WHERE ' . $source->escape("id IN (SELECT id FROM {$sourceName}.z_filter)")
            . ' INVALIDATE_QUERY ' . $source->escape("SELECT count() FROM {$sourceName}.z_invalidation") . ')) LAYOUT(HASHED()) LIFETIME(0)');
        // A constant default loads the dictionary during CREATE, even with canonical declared columns.
        $source->unprepared("CREATE TABLE b_defaults (label String DEFAULT dictGet('{$sourceName}.a_lookup', 'label', toUInt64(1))) ENGINE=Memory");
        $source->unprepared('CREATE MATERIALIZED VIEW c_owned ENGINE=Memory AS SELECT id FROM source');
        $path = $this->directory . '/ordered.sql';
        $source->getSchemaState()->withMigrationTable(null)->dump($source, $path);
        $contents = (new Filesystem)->get($path);

        $this->assertLessThan(strpos($contents, '.a_lookup'), strpos($contents, '.z_filter'));
        $this->assertLessThan(strpos($contents, '.a_lookup'), strpos($contents, '.z_invalidation'));
        $this->assertLessThan(strpos($contents, '.b_defaults'), strpos($contents, '.a_lookup'));
        $this->assertStringNotContainsString('.inner_id.', $contents);
        $schema->createDatabase($targetName);
        $target = ClickHouse::connection('dump_order_target');
        $target->getSchemaState()->load($path);
        $target->unprepared("INSERT INTO source VALUES (1, 'restored')");
        $target->unprepared('INSERT INTO z_filter VALUES (1)');
        $target->unprepared('SYSTEM RELOAD DICTIONARY a_lookup');
        $target->unprepared('INSERT INTO b_defaults FORMAT JSONEachRow {}');

        $this->assertSame('restored', $target->scalar('SELECT label FROM b_defaults', [], false));
        $this->assertSame('1', $target->scalar('SELECT id FROM c_owned', [], false));
    }
}
