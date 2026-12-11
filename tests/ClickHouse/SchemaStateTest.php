<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Schema\Builder;
use Hypervel\ClickHouse\Schema\SchemaState;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_column;
use function array_map;
use function explode;
use function implode;
use function iterator_to_array;
use function json_decode;
use function json_encode;
use function substr;
use function trim;

class SchemaStateTest extends TestCase
{
    use VerifiesDoubles;

    protected const string SIGNATURE = "-- Hypervel ClickHouse database-neutral schema\n";

    #[DataProvider('missingPrerequisites')]
    public function testUnmaskedIntrospectionIsRequiredBeforeReadingOrWritingSchema(bool $setting, bool $privilege, string $requirement): void
    {
        $connection = $this->connection();
        $schema = Double::for(new Builder($connection))->passthru();
        $connection->expects('getSchemaBuilder')->returns($schema);
        $schema->expects('getSchemaObjects')->never();
        $schema->expects('getLocalClusters')->never();
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('replace')->never();
        $this->expectGates($connection, $setting, $privilege);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($requirement);
        $connection->getSchemaState($files)->dump($connection, '/schema.sql');
    }

    /**
     * Both server policy and effective account permission are prerequisites.
     */
    public static function missingPrerequisites(): iterable
    {
        yield 'server setting disabled' => [false, true, 'display_secrets_in_show_and_select'];
        yield 'effective privilege missing' => [true, false, 'displaySecretsInShowAndSelect privilege'];
    }

    public function testEmptySchemaReplacesTheFileOnceWithoutRenderingOrMigrationQueries(): void
    {
        $connection = $this->connection();
        $this->expectGates($connection);
        $this->snapshot($connection, []);
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('replace')->with('/schema.sql', self::SIGNATURE);
        $state = $connection->getSchemaState($files, static fn () => throw new RuntimeException('No process should run.'));
        $this->assertInstanceOf(SchemaState::class, $state);
        $this->assertNotSame($state, $connection->getSchemaState($files));
        $state->dump($connection, '/schema.sql');
    }

    public function testSnapshotFailureLeavesAnExistingFileUntouched(): void
    {
        $connection = $this->connection();
        $this->expectGates($connection);
        $schema = Double::for(new Builder($connection))->passthru();
        $connection->expects('getSchemaBuilder')->returns($schema);
        $failure = new RuntimeException('Display setting violates an account constraint.');
        $schema->expects('getSchemaObjects')->with(true)->throws($failure);
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('replace')->never();
        $this->expectExceptionObject($failure);
        $connection->getSchemaState($files)->dump($connection, '/schema.sql');
    }

    public function testRenderingUsesAnOrderedExternalTableAndOnlyThenReplacesTheFile(): void
    {
        $connection = $this->connection();
        $this->expectGates($connection);
        $this->snapshot($connection, [$this->object('z'), $this->object('a')]);
        $connection->expects('selectResult')->with(
            $connection->getSchemaGrammar()->compileFormatSchemaDefinitions(),
            [],
            false,
            Argument::type(QueryOptions::class),
        )->resolves(function (string $sql, array $bindings, bool $read, QueryOptions $options): Result {
            $this->assertFalse($options->retryOnConnectionLoss);
            $this->assertCount(1, $options->externalTables);
            $table = $options->externalTables[0];
            $this->assertSame('_schema_definitions', $table->name);
            $upload = implode('', iterator_to_array($table->prepare()));
            $rows = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", trim($upload)));
            $this->assertSame([0, 1], array_column($rows, 'position'));
            $first = json_decode($rows[0]['definition'], flags: JSON_THROW_ON_ERROR);
            $this->assertSame('a', $first->table);
            $this->assertSame('__hypervel_schema_database_identifier__', $first->database);

            return $this->queryResult([
                ['position' => '0', 'sql' => 'CREATE TABLE a (id UInt64) ENGINE=Memory'],
                ['position' => '1', 'sql' => 'CREATE TABLE z (id UInt64) ENGINE=Memory'],
            ]);
        });
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('replace')->with('/schema.sql', self::SIGNATURE
            . "CREATE TABLE a (id UInt64) ENGINE=Memory;\n\nCREATE TABLE z (id UInt64) ENGINE=Memory;\n");
        $connection->getSchemaState($files)->dump($connection, '/schema.sql');
    }

    #[DataProvider('dictionarySources')]
    public function testDictionarySourceRefusalIsLimitedToReferencesThatNeedRetargeting(array $fields, ?array $query, bool $refuse): void
    {
        $connection = $this->connection();
        $this->expectGates($connection);
        $object = $this->object('lookup');
        $object['engine'] = 'Dictionary';
        $definition = json_decode($object['definition'], true, flags: JSON_THROW_ON_ERROR);
        $pairs = [];

        foreach ($fields as $name => $value) {
            $pairs[] = ['type' => 'Pair', 'first' => $name, 'second' => [
                'type' => 'Literal', 'value' => ['field_type' => 'String', 'value' => $value],
            ]];
        }

        $definition['dictionary'] = ['type' => 'Dictionary', 'source' => ['name' => 'clickhouse', 'elements' => ['children' => $pairs]]];
        $object['definition'] = json_encode($definition, JSON_THROW_ON_ERROR);
        $this->snapshot($connection, [$object, $this->object('source')]);
        $grammar = $connection->getSchemaGrammar();

        if ($query !== null) {
            $connection->expects('selectResult')->with(
                $grammar->compileParseSchemaDefinitions(),
                [],
                false,
                Argument::type(QueryOptions::class),
            )->returns($this->queryResult([['position' => '0', 'definition' => json_encode($query, JSON_THROW_ON_ERROR)]]));
        }

        $files = Double::for(Filesystem::class)->strict();

        if ($refuse) {
            $files->expects('replace')->never();
            $connection->expects('selectResult')->never()->with($grammar->compileFormatSchemaDefinitions(), Argument::any(), Argument::any(), Argument::any());
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Cannot determine dictionary [lookup] source locality');
        } else {
            $connection->expects('selectResult')->with(
                $grammar->compileFormatSchemaDefinitions(),
                [],
                false,
                Argument::type(QueryOptions::class),
            )->resolves(function (string $sql, array $bindings, bool $read, QueryOptions $options) use ($definition): Result {
                $upload = implode('', iterator_to_array($options->externalTables[0]->prepare()));
                $first = json_decode(explode("\n", $upload)[0], true, flags: JSON_THROW_ON_ERROR);
                $prepared = json_decode($first['definition'], true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame('__hypervel_schema_database_identifier__', $prepared['database']);
                $this->assertSame($definition['dictionary']['source'], $prepared['dictionary']['source']);

                return $this->queryResult([['position' => '0', 'sql' => 'CREATE DICTIONARY lookup'], ['position' => '1', 'sql' => 'CREATE TABLE source']]);
            });
            $files->expects('replace')->with('/schema.sql', self::SIGNATURE . "CREATE DICTIONARY lookup;\n\nCREATE TABLE source;\n");
        }

        $connection->getSchemaState($files)->dump($connection, '/schema.sql');
    }

    /**
     * Separate deployment-owned configuration from local source SQL and ordinary values.
     */
    public static function dictionarySources(): iterable
    {
        $local = ['type' => 'SelectQuery', 'table' => ['type' => 'TableIdentifier', 'name' => 'analytics.source', 'name_parts' => ['analytics', 'source']]];
        $literal = ['type' => 'SelectQuery', 'select' => ['type' => 'Literal', 'value' => ['field_type' => 'String', 'value' => 'analytics.source']]];

        yield 'named collection keeps deployment configuration' => [['name' => 'credentials', 'table' => 'source'], null, false];
        yield 'named collection inline database requires refusal' => [['name' => 'credentials', 'db' => 'analytics', 'table' => 'source'], null, true];
        yield 'named collection local query requires refusal' => [['name' => 'credentials', 'query' => 'SELECT * FROM analytics.source'], $local, true];
        yield 'unknown source ordinary query literal stays unchanged' => [['host' => 'remote', 'query' => "SELECT 'analytics.source'"], $literal, false];
        yield 'unknown source invalidation query requires refusal' => [['name' => 'credentials', 'invalidate_query' => 'SELECT * FROM analytics.source'], $local, true];
        yield 'proven remote database and query stay unchanged' => [['host' => 'remote', 'db' => 'analytics', 'query' => 'SELECT * FROM analytics.source'], $local, false];
    }

    #[DataProvider('markers')]
    public function testOriginalMarkerCollisionsFailBeforeRendering(string $marker): void
    {
        $connection = $this->connection();
        $this->expectGates($connection);
        $object = $this->object('source');
        $object['create_table_query'] .= ' COMMENT ' . $connection->escape($marker);
        $this->snapshot($connection, [$object]);
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('replace')->never();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('reserved database marker');
        $connection->getSchemaState($files)->dump($connection, '/schema.sql');
    }

    /**
     * Reserve only the four contexts used in generated schema files.
     */
    public static function markers(): iterable
    {
        foreach (['identifier', 'string', 'nested_identifier', 'nested_string'] as $context) {
            yield $context => ['__hypervel_schema_database_' . $context . '__'];
        }
    }

    public function testLoadingReplacesAllQuotingContextsOnceAndPreservesViewParameters(): void
    {
        $database = "tenant.`'\\\n__hypervel_schema_database_string__";
        $connection = $this->connection($database);
        $files = Double::for(Filesystem::class)->strict();
        $body = self::SIGNATURE . "SELECT __hypervel_schema_database_identifier__, '__hypervel_schema_database_string__', "
            . "'__hypervel_schema_database_nested_identifier__', '__hypervel_schema_database_nested_string__';\n"
            . 'CREATE VIEW parameters AS SELECT {value:UInt64};';
        $files->expects('get')->with('/schema.sql')->returns($body);
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($database);
        $string = substr($connection->escape($database, true), 1, -1);
        $expected = self::SIGNATURE . 'SELECT ' . $identifier . ", '" . $string . "', "
            . $connection->escape($identifier, true) . ', ' . $connection->escape($string, true);
        $options = QueryOptions::make()->settings(['alter_sync' => 2, ...Connection::DDL_COMPLETION_SETTINGS]);
        $connection->expects('unprepared')->ordered()->with($expected, $options)->returns(true);
        $connection->expects('unprepared')->ordered()->with('CREATE VIEW parameters AS SELECT {value:UInt64}', $options)->returns(true);
        $connection->getSchemaState($files)->load('/schema.sql');
    }

    public function testHandwrittenSqlIsNotTreatedAsATemplate(): void
    {
        $connection = $this->connection();
        $files = Double::for(Filesystem::class)->strict();
        $sql = "SELECT '__hypervel_schema_database_string__;?'; /* comment ; */ SELECT {x:UInt64};";
        $files->expects('get')->with('/manual.sql')->returns($sql);
        $options = QueryOptions::make()->settings(['alter_sync' => 2, ...Connection::DDL_COMPLETION_SETTINGS]);
        $connection->expects('unprepared')->ordered()->with("SELECT '__hypervel_schema_database_string__;?'", $options)->returns(true);
        $connection->expects('unprepared')->ordered()->with('/* comment ; */ SELECT {x:UInt64}', $options)->returns(true);
        $connection->getSchemaState($files)->load('/manual.sql');
    }

    public function testLoadStopsAtTheFailingStatementWithoutRetryOrReclassification(): void
    {
        $connection = $this->connection();
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('get')->with('/schema.sql')->returns('SELECT 1; SELECT 2; SELECT 3;');
        $options = QueryOptions::make()->settings(['alter_sync' => 2, ...Connection::DDL_COMPLETION_SETTINGS]);
        $connection->expects('unprepared')->ordered()->with('SELECT 1', $options)->returns(true);
        $failure = new RuntimeException('statement failed');
        $connection->expects('unprepared')->ordered()->with('SELECT 2', $options)->throws($failure);
        $this->expectExceptionObject($failure);
        $connection->getSchemaState($files)->load('/schema.sql');
    }

    /**
     * Pin the two writer-only prerequisite reads and their execution order.
     */
    protected function expectGates(Connection $connection, bool $setting = true, bool $privilege = true): void
    {
        foreach (["select getServerSetting('display_secrets_in_show_and_select')" => $setting,
            'check grant displaySecretsInShowAndSelect on *.*' => $privilege] as $sql => $value) {
            $connection->expects('selectResult')->ordered()->with(
                $sql,
                [],
                false,
                Argument::satisfies(static fn (QueryOptions $options): bool => ! $options->retryOnConnectionLoss && $options->externalTables === [])
            )
                ->returns($this->queryResult([['allowed' => $value]]));

            if (! $value) {
                break;
            }
        }
    }

    /**
     * Stub the shared snapshot without permitting ordinary redacted introspection.
     */
    protected function snapshot(Connection $connection, array $objects): void
    {
        $schema = Double::for(new Builder($connection))->passthru();
        $connection->expects('getSchemaBuilder')->returns($schema);
        $schema->expects('getSchemaObjects')->with(true)->returns($objects);
        $schema->expects('getLocalClusters')->with()->returns([]);
    }

    /**
     * Use a complete native snapshot row without a running server.
     */
    protected function object(string $name): array
    {
        return [
            'database' => 'analytics', 'name' => $name, 'engine' => 'Memory',
            'definition' => json_encode(['type' => 'CreateQuery', 'database' => 'analytics', 'table' => $name], JSON_THROW_ON_ERROR),
            'create_table_query' => 'CREATE TABLE analytics.' . $name . ' (id UInt64) ENGINE=Memory',
            'loading_dependencies_database' => [], 'loading_dependencies_table' => [],
            'dependencies_database' => [], 'dependencies_table' => [], 'target_database' => '', 'target_table' => '',
        ];
    }

    /**
     * Return completed object rows in the connection's native result shape.
     */
    protected function queryResult(array $rows): Result
    {
        return new Result(new Collection(array_map(static fn (array $row): object => (object) $row, $rows)), [], 'schema');
    }

    /**
     * Mock only execution while keeping connection grammars and factories intact.
     */
    protected function connection(string $database = 'analytics'): Connection
    {
        $config = ['name' => 'analytics', 'driver' => 'clickhouse', 'database' => $database, 'host' => 'not-opened.invalid', 'username' => 'default', 'password' => ''];
        $connection = Double::for(new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder
        ))->passthru();
        $connection->useDefaultSchemaGrammar();

        return $connection;
    }
}
