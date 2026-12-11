<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Query\Processor;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Schema\Builder;
use Hypervel\ClickHouse\Schema\Grammar;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class SchemaIntrospectionTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('schemas')]
    public function testListingScopesDoNotApplyTablePrefixes(array|string|null $schema, string $predicate): void
    {
        $connection = $this->connection();
        $grammar = $connection->getSchemaGrammar();
        $this->assertSame('select name, database as schema, total_bytes as size, comment, engine from system.tables where '
            . $predicate . " and not is_temporary and engine not in ('View', 'MaterializedView', 'Dictionary') order by database, name", $grammar->compileTables($schema));
        $this->assertSame('select name, database as schema, as_select as definition from system.tables where '
            . $predicate . " and not is_temporary and engine in ('View', 'MaterializedView') order by database, name", $grammar->compileViews($schema));
        $this->assertStringContainsString('from system.dictionaries where ' . $predicate, $grammar->compileDictionaries($schema));
        $this->assertStringNotContainsString('parseQueryToJSON', $grammar->compileTables($schema));
    }

    /**
     * Cover default scope, literal names, and explicit system inspection.
     */
    public static function schemas(): iterable
    {
        $users = "database not in ('system', 'INFORMATION_SCHEMA', 'information_schema')";
        yield [null, $users];
        yield [[], $users];
        yield ['0', "database in ('0')"];
        yield [['system', "tenant's"], "database in ('system', 'tenant\\'s')"];
    }

    public function testIndexSqlUsesNativeNodesAndOneBasedSelectChildren(): void
    {
        $grammar = $this->connection()->getSchemaGrammar();
        $expressions = static fn (string $value): string => "arrayMap(node -> if(JSONExtractString(node, 'type') = 'Identifier', "
            . "JSONExtractString(node, 'name'), NULL), JSONExtractArrayRaw(parseQueryToJSON(concat('SELECT ', "
            . $value . ")), 'list_of_selects', 'children', 1, 'select', 'children'))";

        $this->assertSame(
            "select * from (select 'primary' as name, " . $expressions("if(empty(primary_key), '0', primary_key)")
            . " as key_columns, if(empty(sorting_key), NULL, 'sparse') as type, true as primary from system.tables where database = currentDatabase() and system.tables.name = 'events' and not empty(primary_key)"
            . ' union all select name, ' . $expressions('expr')
            . " as key_columns, type, false as primary from system.data_skipping_indices where database = currentDatabase() and table = 'events') order by primary desc, name",
            $grammar->compileIndexes(null, 'events')
        );
    }

    #[DataProvider('metadataTimeouts')]
    public function testFrameworkMethodsUseWriterQueriesAndTheNativeProcessor(?int $timeout): void
    {
        $connection = Double::for($this->connection())->passthru();
        $grammar = $connection->getSchemaGrammar();
        $options = Argument::satisfies(static fn (QueryOptions $options): bool => $options->timeout === $timeout && $options->retryOnConnectionLoss === false);
        $connection->expects('selectResult')->with($grammar->compileSchemas(), [], false, $options)
            ->returns(new Result(new Collection([(object) ['name' => 'analytics', 'default' => 1]]), [], 'schemas'));
        $connection->expects('selectResult')->with($grammar->compileTables('analytics'), [], false, $options)
            ->returns(new Result(new Collection([(object) ['name' => 'app_events', 'schema' => 'analytics', 'size' => '18446744073709551615', 'engine' => 'Null']]), [], 'tables'));
        $connection->expects('selectResult')->with($grammar->compileViews('analytics'), [], false, $options)
            ->returns(new Result(new Collection([(object) ['name' => 'app_view', 'schema' => 'analytics', 'definition' => 'SELECT id FROM app_events']]), [], 'views'));
        $connection->expects('selectResult')->with($grammar->compileColumns("tenant's", 'app_events'), [], false, $options)
            ->returns(new Result(new Collection([(object) ['name' => 'id', 'type' => 'UInt64', 'default_kind' => '', 'default_expression' => '', 'comment' => '']]), [], 'columns'));
        $connection->expects('selectResult')->times(3)->with($grammar->compileIndexes("tenant's", 'app_events'), [], false, $options)
            ->returns(new Result(new Collection([(object) ['name' => 'primary', 'key_columns' => ['id', null], 'type' => 'sparse', 'primary' => true]]), [], 'indexes'));
        $connection->expects('selectResult')->with($grammar->compileTableExists('analytics', 'app_events'), [], false, $options)
            ->returns(new Result(new Collection([(object) ['exists' => 1]]), [], 'exists'));
        $schema = (new Builder($connection))->timeout(9)->timeout($timeout);

        $this->assertInstanceOf(Processor::class, $connection->getPostProcessor());
        $this->assertSame([['name' => 'analytics', 'path' => null, 'default' => true]], $schema->getSchemas());
        $this->assertSame([['name' => 'app_events', 'schema' => 'analytics', 'schema_qualified_name' => 'analytics.app_events', 'size' => null, 'comment' => null, 'collation' => null, 'engine' => 'Null', 'partition_of' => null]], $schema->getTables('analytics'));
        $this->assertSame([['name' => 'app_view', 'schema' => 'analytics', 'schema_qualified_name' => 'analytics.app_view', 'definition' => 'SELECT id FROM app_events']], $schema->getViews('analytics'));
        $this->assertSame(['id'], $schema->getColumnListing("tenant's.events"));
        $this->assertFalse($schema->hasIndex("tenant's.events", ['id', 'cityHash64(region, service)'], 'sparse'));
        $this->assertTrue($schema->hasIndex("tenant's.events", 'primary', 'sparse'));
        $this->assertFalse($schema->hasIndex("tenant's.events", 'primary', 'unique'));
        $this->assertTrue($schema->hasTable('analytics.events'));
    }

    /**
     * Provide an explicit timeout and a cleared override.
     */
    public static function metadataTimeouts(): iterable
    {
        yield 'override' => [7];
        yield 'clear' => [null];
    }

    public function testKeyValuePrimaryMetadataRetainsFrameworkPrimaryDetectionWithoutSparseOrUniqueSemantics(): void
    {
        $connection = Double::for($this->connection())->passthru();
        $connection->expects('selectResult')->times(3)
            ->returns(new Result(new Collection([(object) ['name' => 'primary', 'key_columns' => ['id'], 'type' => null, 'primary' => true]]), [], 'indexes'));
        $schema = new Builder($connection);

        $this->assertTrue($schema->hasIndex('keys', ['id'], 'primary'));
        $this->assertFalse($schema->hasIndex('keys', ['id'], 'sparse'));
        $this->assertFalse($schema->hasIndex('keys', ['id'], 'unique'));
    }

    public function testDetailedTableMetadataPreservesExactValuesAndWriterRouting(): void
    {
        $connection = Double::for($this->connection())->passthru();
        $grammar = $connection->getSchemaGrammar();
        $row = (object) [
            'database' => 'analytics', 'name' => 'app_events', 'engine' => 'MergeTree', 'engine_full' => 'MergeTree ORDER BY id',
            'sorting_key' => 'id, cityHash64(region, service)', 'primary_key' => 'id', 'partition_key' => 'toYYYYMM(at)',
            'sampling_key' => 'id', 'unique_key' => '', 'create_table_query' => 'CREATE TABLE app_events (id UInt64) ENGINE = MergeTree ORDER BY id',
            'comment' => 'events', 'storage_policy' => 'default', 'total_rows' => '18446744073709551615', 'total_bytes' => '9223372036854775808',
            'total_bytes_uncompressed' => null, 'ttl' => null, 'settings' => '[{"name":"merge_selector_base","value":{"field_type":"Float64","value":1}}]',
        ];
        $index = (object) ['name' => 'ByRegion', 'type' => 'bloom_filter', 'type_full' => 'BLOOM_FILTER(0.01)', 'expr' => 'region', 'creation' => 'Explicit',
            'granularity' => '4', 'data_compressed_bytes' => '18446744073709551615', 'data_uncompressed_bytes' => '0', 'marks_bytes' => '16'];
        $projection = (object) ['name' => 'by_id', 'type' => 'Normal', 'sorting_key' => ['id'], 'query' => 'SELECT id ORDER BY id', 'settings' => MapValue::fromArray(['index_granularity' => '1024'])];
        foreach ([$grammar->compileDescribeTable('analytics', 'app_events') => [$row],
            $grammar->compileSkipIndexes('analytics', 'app_events') => [$index],
            $grammar->compileProjections('analytics', 'app_events') => [$projection]] as $sql => $rows) {
            $connection->expects('selectResult')->with($sql, [], false, Argument::satisfies(static fn (QueryOptions $options): bool => $options->timeout === 7 && $options->retryOnConnectionLoss === false))
                ->returns(new Result(new Collection($rows), [], 'metadata'));
        }
        $connection->expects('selectResult')->with('describe table `app_events`', [], false, Argument::satisfies(static fn (QueryOptions $options): bool => $options->timeout === 7 && $options->retryOnConnectionLoss === false && $options->settings === [
            'describe_include_subcolumns' => 0, 'describe_include_virtual_columns' => 0, 'describe_compact_output' => 0, 'describe_extend_object_types' => 0,
        ]))
            ->returns(new Result(new Collection([(object) ['name' => 'id', 'type' => 'UInt64', 'default_type' => '', 'default_expression' => '', 'comment' => '', 'codec_expression' => '', 'ttl_expression' => '']]), [], 'columns'));

        $table = (new Builder($connection))->timeout(7)->describeTable('events');
        $this->assertSame($row->create_table_query, $table->createTableQuery);
        $this->assertSame($row->sorting_key, $table->sortingKey);
        $this->assertSame('', $table->uniqueKey);
        $this->assertSame('18446744073709551615', $table->totalRows);
        $this->assertSame('9223372036854775808', $table->totalBytes);
        $this->assertNull($table->totalBytesUncompressed);
        $this->assertNull($table->ttl);
        $this->assertSame(['merge_selector_base' => 1.0], $table->settings);
        $this->assertSame('UInt64', (string) $table->columns[0]->type);
        $this->assertSame('ByRegion', $table->skipIndexes[0]->name);
        $this->assertSame('BLOOM_FILTER(0.01)', $table->skipIndexes[0]->typeFull);
        $this->assertSame('18446744073709551615', $table->skipIndexes[0]->compressedBytes);
        $this->assertSame(['index_granularity' => '1024'], $table->projections[0]->settings);
    }

    public function testMissingDetailedTableFailsWithoutFetchingOtherMetadata(): void
    {
        $connection = Double::for($this->connection())->passthru();
        $connection->expects('selectResult')->returns(new Result(new Collection, [], 'missing'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Table [analytics.app_missing] was not found.');
        (new Builder($connection))->describeTable('missing');
    }

    public function testRelationalMetadataAndConstraintScopesNeedNoRequests(): void
    {
        $connection = $this->connection();
        $schema = $connection->getSchemaBuilder();
        $this->assertSame(['analytics'], $schema->getCurrentSchemaListing());
        $this->assertSame([], $schema->getTypes());
        $this->assertSame([], $schema->getForeignKeys('events'));
        $this->assertTrue($schema->enableForeignKeyConstraints());
        $this->assertTrue($schema->disableForeignKeyConstraints());
        $this->assertSame(42, $schema->withoutForeignKeyConstraints(fn () => $schema->withoutForeignKeyConstraints(fn () => 42)));
        $this->assertSame([], $connection->pretend(function () use ($schema): void {
            $this->assertSame(42, $schema->withoutForeignKeyConstraints(fn () => 42));
        }));
    }

    /**
     * Construct an unopened native connection with the real grammar and processor.
     */
    protected function connection(): Connection
    {
        $config = ['name' => 'analytics', 'driver' => 'clickhouse', 'database' => 'analytics', 'prefix' => 'app_', 'host' => 'not-opened.invalid', 'username' => 'default', 'password' => ''];
        $connection = new Connection($config, new EndpointSelector($config, new ConfigurationUrlParser), new RequestCompiler(new SqlLexer, new BinaryJsonEncoder), new BinaryJsonDecoder, new ValueDecoder);
        $connection->useDefaultSchemaGrammar();

        return $connection;
    }
}
