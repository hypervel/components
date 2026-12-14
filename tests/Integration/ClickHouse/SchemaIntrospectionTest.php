<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\ClickHouse\Schema\DictionaryDefinition;
use Hypervel\ClickHouse\Schema\MaterializedViewDefinition;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_any;
use function array_column;
use function array_keys;
use function str_starts_with;
use function strtolower;

class SchemaIntrospectionTest extends TestCase
{
    public function testFrameworkListingsDistinguishTablesViewsAndDictionaries(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster();
        $name = 'inspection_' . strtolower(Str::random(16));
        $view = $name . '_view';
        $materialized = $name . '_materialized';
        $dictionary = $name . '_dictionary';
        $database = $connection->getDatabaseName();

        try {
            $schema->create($name, function (Blueprint $table): void {
                $table->uint64('id');
                $table->string('value')->nullable()->default('missing')->comment('label');
                $table->uint64('derived')->storedAs('id + 1');
                $table->engine('Null');
            });
            $connection->statement('CREATE VIEW ' . $connection->getQueryGrammar()->wrapTable($view) . ' AS SELECT id FROM '
                . $connection->getQueryGrammar()->wrapTable($name));
            $schema->createMaterializedView($materialized, function (MaterializedViewDefinition $definition) use ($connection, $name): void {
                $definition->engine('MergeTree')->orderBy('id')->as($connection->table($name)->select('id'));
            });
            $schema->createDictionary($dictionary, function (DictionaryDefinition $definition) use ($name): void {
                $definition->primaryKey('id', Type::uint64());
                $definition->column('value', Type::string());
                $definition->source("CLICKHOUSE(TABLE '{$name}')")->layout('HASHED()')->lifetime(0)->comment('unloaded');
            });

            $tables = array_column($schema->getTables($database), null, 'name');
            $views = array_column($schema->getViews($database), null, 'name');
            $this->assertSame('Null', $tables[$name]['engine']);
            $this->assertSame($database . '.' . $name, $tables[$name]['schema_qualified_name']);
            $this->assertArrayNotHasKey($view, $tables);
            $this->assertArrayNotHasKey($materialized, $tables);
            $this->assertArrayNotHasKey($dictionary, $tables);
            $this->assertArrayHasKey($view, $views);
            $this->assertArrayHasKey($materialized, $views);
            $this->assertStringContainsString('SELECT id', $views[$view]['definition']);
            $this->assertTrue(array_any(array_keys($tables), static fn (string $table): bool => str_starts_with($table, '.inner_id.')));
            $this->assertSame([], $schema->getTables('missing_' . $name));
            $this->assertSame($tables[$name], array_column($schema->getTables(), null, 'name')[$name]);
            $this->assertSame($tables[$name], array_column($schema->getTables([]), null, 'name')[$name]);
            $schemas = array_column($schema->getSchemas(), null, 'name');
            $this->assertTrue($schemas[$database]['default']);
            $this->assertArrayNotHasKey('system', $schemas);
            $this->assertArrayNotHasKey('INFORMATION_SCHEMA', $schemas);
            $this->assertArrayNotHasKey('information_schema', $schemas);

            $columns = $schema->getColumns($name);
            $this->assertSame(['id', 'value', 'derived'], array_column($columns, 'name'));
            $this->assertSame('uint64', $columns[0]['type_name']);
            $this->assertFalse($columns[0]['auto_increment']);
            $this->assertSame('Nullable(String)', $columns[1]['type']);
            $this->assertTrue($columns[1]['nullable']);
            $this->assertSame("'missing'", $columns[1]['default']);
            $this->assertSame('label', $columns[1]['comment']);
            $this->assertSame(['type' => 'stored', 'expression' => 'id + 1'], $columns[2]['generation']);
            $this->assertSame([], $schema->getForeignKeys($name));
            $this->assertSame([], $schema->getTypes());

            $dictionaries = array_column($schema->dictionaries($database), null, 'name');
            $metadata = $dictionaries[$dictionary];
            $this->assertSame($database, $metadata->database);
            $this->assertSame('NOT_LOADED', $metadata->status);
            $this->assertSame('UInt64', (string) $metadata->keys['id']);
            $this->assertSame('String', (string) $metadata->attributes['value']);
            $this->assertSame('0', $metadata->queryCount);
            $this->assertSame('0', $metadata->bytesAllocated);
            $this->assertSame('0', $metadata->lifetimeMin);
            $this->assertSame('0', $metadata->lifetimeMax);
            $this->assertSame('unloaded', $metadata->comment);
            $this->assertSame('', $metadata->lastException);
        } finally {
            $schema->dropDictionaryIfExists($dictionary);
            $schema->dropIfExists($materialized);
            $schema->dropIfExists($view);
            $schema->dropIfExists($name);
        }
    }

    public function testIndexesRetainExpressionOrderAndQuotedCommas(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $name = 'index_inspection_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapTable($name);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, `odd,name` String, region String, at DateTime,
                INDEX ByPair (region, toStartOfDay(at)) TYPE minmax GRANULARITY 2,
                INDEX ByName `odd,name` TYPE bloom_filter(0.01) GRANULARITY 4)
                ENGINE = MergeTree ORDER BY (region, cityHash64(id, `odd,name`))");
            $indexes = $schema->getIndexes($name);
            $this->assertSame(['primary', 'ByName', 'ByPair'], array_column($indexes, 'name'));
            $this->assertSame([], $indexes[0]['columns']);
            $this->assertSame(['region', null], $indexes[0]['key_columns']);
            $this->assertSame('sparse', $indexes[0]['type']);
            $this->assertTrue($indexes[0]['primary']);
            $this->assertFalse($indexes[0]['unique']);
            $this->assertFalse($indexes[0]['partial']);
            $this->assertSame(['odd,name'], $indexes[1]['columns']);
            $this->assertSame(['odd,name'], $indexes[1]['key_columns']);
            $this->assertSame('bloom_filter', $indexes[1]['type']);
            $this->assertFalse($indexes[1]['primary']);
            $this->assertSame([], $indexes[2]['columns']);
            $this->assertSame(['region', null], $indexes[2]['key_columns']);
            $this->assertTrue($schema->hasIndex($name, 'primary', 'sparse'));
            $this->assertFalse($schema->hasIndex($name, ['region'], 'sparse'));
            $definition = $schema->describeTable($name);
            $this->assertSame('region, cityHash64(id, `odd,name`)', $definition->primaryKey);
            $this->assertSame('region, toStartOfDay(at)', array_column($definition->skipIndexes, 'expression', 'name')['ByPair']);
        } finally {
            $schema->dropIfExists($name);
        }
    }

    #[DataProvider('keyValueStorage')]
    public function testKeyValuePrimaryKeysHaveNoSparseIndexType(bool $view): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $name = 'key_value_' . strtolower(Str::random(16));

        try {
            if ($view) {
                $schema->createMaterializedView($name, function (MaterializedViewDefinition $definition) use ($connection): void {
                    $definition->engine('EmbeddedRocksDB')->primary('id')
                        ->as($connection->query()->selectRaw("toUInt64(1) as id, 'stored' as value"));
                });
            } else {
                $schema->create($name, function (Blueprint $table): void {
                    $table->uint64('id')->primary();
                    $table->string('value');
                    $table->engine('EmbeddedRocksDB');
                });
            }

            $this->assertSame([
                ['name' => 'primary', 'columns' => ['id'], 'key_columns' => ['id'], 'type' => null, 'unique' => false, 'primary' => true, 'partial' => false],
            ], $schema->getIndexes($name));
            $this->assertTrue($schema->hasIndex($name, ['id'], 'primary'));
        } finally {
            $schema->dropIfExists($name);
        }
    }

    /**
     * Cover direct tables and materialized views with owned key-value storage.
     */
    public static function keyValueStorage(): iterable
    {
        yield 'table' => [false];
        yield 'owned view' => [true];
    }

    public function testEmptySortingKeyHasNoPrimaryIndex(): void
    {
        $schema = ClickHouse::connection()->getSchemaBuilder();
        $name = 'empty_key_' . strtolower(Str::random(16));

        try {
            $schema->create($name, function (Blueprint $table): void {
                $table->uint64('id');
                $table->orderBy();
            });
            $this->assertSame([], $schema->getIndexes($name));
        } finally {
            $schema->dropIfExists($name);
        }
    }

    public function testDetailedStorageMetadataRetainsNativeTypesSettingsAndProjections(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $name = 'storage_inspection_' . strtolower(Str::random(16));

        try {
            $schema->create($name, function (Blueprint $table) use ($connection): void {
                $table->uint64('id');
                $table->dateTime('at', 0)->codec('Delta', 'ZSTD(3)');
                $table->orderBy('id');
                $table->ttl('at + INTERVAL 90 DAY');
                $table->skipIndex('ByTime', 'at', 'minmax', 2);
                $table->projection('by_time', $connection->query()->select(['at', 'id'])->orderBy('at'));
                $table->settings(['merge_selector_base' => 1.0, 'index_granularity' => 1024]);
                $table->comment('storage metadata');
            });
            $projection = $schema->projections($name)[0];
            $this->assertSame('by_time', $projection->name);
            $this->assertSame('Normal', $projection->type);
            $this->assertSame(['at'], $projection->sortingKey);
            $this->assertStringContainsString('ORDER BY at', $projection->query);
            $this->assertSame('Delta(4), ZSTD(3)', $schema->describeColumns($name)[1]->codec);
            $metadata = $schema->describeTable($name);
            $this->assertSame($connection->getDatabaseName(), $metadata->database);
            $this->assertSame($name, $metadata->name);
            $this->assertSame('MergeTree', $metadata->engine);
            $this->assertSame('(id)', $metadata->sortingKey);
            $this->assertSame('(id)', $metadata->primaryKey);
            $this->assertSame('', $metadata->uniqueKey);
            $this->assertSame('at + toIntervalDay(90)', $metadata->ttl);
            $this->assertSame(1.0, $metadata->settings['merge_selector_base']);
            $this->assertSame(1024, $metadata->settings['index_granularity']);
            $this->assertSame('storage metadata', $metadata->comment);
            $this->assertSame('default', $metadata->storagePolicy);
            $this->assertSame('0', $metadata->totalRows);
            $this->assertSame('0', $metadata->totalBytes);
            $this->assertSame('Delta(4), ZSTD(3)', $metadata->columns[1]->codec);
            $this->assertSame('ByTime', $metadata->skipIndexes[0]->name);
            $this->assertSame('2', $metadata->skipIndexes[0]->granularity);
            $this->assertSame('Explicit', $metadata->skipIndexes[0]->creation);
            $this->assertSame('by_time', $metadata->projections[0]->name);
            $this->assertSame(['at'], $metadata->projections[0]->sortingKey);
            $this->assertStringContainsString('ORDER BY at', $metadata->projections[0]->query);
        } finally {
            $schema->dropIfExists($name);
        }
    }

    public function testTableWithoutStorageClausesHasAbsentTtlAndSettings(): void
    {
        $schema = ClickHouse::connection()->getSchemaBuilder();
        $name = 'memory_inspection_' . strtolower(Str::random(16));

        try {
            $schema->create($name, function (Blueprint $table): void {
                $table->uint64('id');
                $table->engine('Memory');
            });
            $metadata = $schema->describeTable($name);
            $this->assertNull($metadata->ttl);
            $this->assertSame([], $metadata->settings);
            $this->assertSame([], $metadata->skipIndexes);
            $this->assertSame([], $metadata->projections);
        } finally {
            $schema->dropIfExists($name);
        }
    }
}
