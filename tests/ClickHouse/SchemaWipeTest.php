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
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class SchemaWipeTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('objectKinds')]
    public function testWipeUsesExactNamesReverseDependenciesAndSelectedKind(bool $views, array $expected): void
    {
        $connection = Double::for($this->connection())->passthru();
        $schema = Double::for(new Builder($connection))->passthru();
        $schema->expects('getSchemaObjects')->with()->returns([
            $this->object('z_source'), $this->object('a_dictionary', 'Dictionary', 'z_source'),
            $this->object('b_view', 'View', 'a_dictionary'), $this->object('c_view', 'MaterializedView', 'b_view'),
        ]);
        $schema->expects('getLocalClusters')->with()->returns(['local']);

        foreach ($expected as $sql) {
            $connection->expects('statementResult')->ordered()->with($sql, [], Argument::satisfies(
                static fn (QueryOptions $options): bool => $options->timeout === 5 && $options->settings === ['alter_sync' => 2, ...Connection::DDL_COMPLETION_SETTINGS]
            ))->returns(new Result(new Collection, [], 'drop'));
        }

        $schema->onCluster('local')->timeout(5);
        $views ? $schema->dropAllViews() : $schema->dropAllTables();
        $this->assertSame('app_', $connection->getTablePrefix());
    }

    /**
     * Preserve the command's distinction between retained views and table storage.
     */
    public static function objectKinds(): iterable
    {
        yield 'tables' => [false, [
            'drop dictionary if exists `analytics`.`a_dictionary` on cluster `local`',
            'drop table if exists `analytics`.`z_source` on cluster `local` sync',
        ]];
        yield 'views' => [true, [
            'drop table if exists `analytics`.`c_view` on cluster `local` sync',
            'drop table if exists `analytics`.`b_view` on cluster `local` sync',
        ]];
    }

    public function testSnapshotScopeAndDisplayPolicyAreOperationLocal(): void
    {
        $connection = Double::for($this->connection())->passthru();
        $grammar = $connection->getSchemaGrammar();
        $sql = 'select database, name, engine, create_table_query, parseQueryToJSON(create_table_query) as definition, '
            . 'loading_dependencies_database, loading_dependencies_table, dependencies_database, dependencies_table, '
            . "target_database, target_table from system.tables where database = 'analytics' and not is_temporary order by name";
        $this->assertSame($sql, $grammar->compileSchemaObjects('analytics'));
        $row = (object) $this->object('table.with.dots');

        $settings = [];
        $connection->expects('selectResult')->times(3)->with($sql, [], false, Argument::satisfies(
            static fn (QueryOptions $options): bool => $options->retryOnConnectionLoss === false && $options->timeout === 5,
        ))->resolves(static function (string $sql, array $bindings, bool $read, QueryOptions $options) use (&$settings, $row): Result {
            $settings[] = $options->settings;

            return new Result(new Collection([$row]), [], 'snapshot');
        });

        $schema = (new Builder($connection))->timeout(5);
        $this->assertSame([(array) $row], $schema->getSchemaObjects());
        $this->assertSame([(array) $row], $schema->getSchemaObjects(true));
        $this->assertSame([(array) $row], $schema->getSchemaObjects());
        $hidden = ['format_display_secrets_in_show_and_select' => 0, 'show_table_uuid_in_table_create_query_if_not_nil' => 0];
        $shown = ['format_display_secrets_in_show_and_select' => 1, 'show_table_uuid_in_table_create_query_if_not_nil' => 0];
        $this->assertSame([$hidden, $shown, $hidden], $settings);
        $this->assertSame('drop table if exists `tenant.with.dot`.`table``name` sync', $grammar->compileDropSchemaObject('tenant.with.dot', 'table`name', 'Memory', null));
    }

    public function testLocalClustersUseTheWriterWithoutRetry(): void
    {
        $connection = Double::for($this->connection())->passthru();
        $connection->expects('selectResult')->with(
            'select distinct cluster from system.clusters where is_local order by cluster',
            [],
            false,
            Argument::satisfies(static fn (QueryOptions $options): bool => $options->timeout === 3 && $options->retryOnConnectionLoss === false),
        )->returns(new Result(new Collection([(object) ['cluster' => 'one'], (object) ['cluster' => 'two']]), [], 'clusters'));
        $this->assertSame(['one', 'two'], (new Builder($connection))->timeout(3)->getLocalClusters());
    }

    public function testCyclesPreventAllWritesAndEmptySnapshotsNeedNoDdl(): void
    {
        $connection = Double::for($this->connection())->passthru();
        $connection->expects('statementResult')->never();
        $schema = Double::for(new Builder($connection))->passthru();
        $schema->expects('getLocalClusters')->times(2)->returns([]);
        $schema->expects('getSchemaObjects')->times(2)->returns([], [$this->object('one', dependency: 'two'), $this->object('two', dependency: 'one')]);
        $schema->dropAllTables();
        $schema->dropAllTypes();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cyclic schema dependencies');
        $schema->dropAllViews();
    }

    public function testWriteFailureStopsTheDropSequenceWithoutRetry(): void
    {
        $connection = Double::for($this->connection())->passthru();
        $schema = Double::for(new Builder($connection))->passthru();
        $schema->expects('getSchemaObjects')->returns([$this->object('one'), $this->object('two')]);
        $schema->expects('getLocalClusters')->returns([]);
        $failure = new RuntimeException('retained dependent');
        $connection->expects('statementResult')->with('drop table if exists `analytics`.`two` sync', [], Argument::type(QueryOptions::class))->throws($failure);
        $this->expectExceptionObject($failure);
        $schema->dropAllTables();
    }

    /**
     * Supply a native row with an optional loading dependency.
     */
    protected function object(string $name, string $engine = 'Memory', ?string $dependency = null): array
    {
        return [
            'database' => 'analytics', 'name' => $name, 'engine' => $engine, 'definition' => '{"type":"CreateQuery"}',
            'loading_dependencies_database' => $dependency === null ? [] : ['analytics'],
            'loading_dependencies_table' => $dependency === null ? [] : [$dependency],
            'dependencies_database' => [], 'dependencies_table' => [], 'target_database' => '', 'target_table' => '',
        ];
    }

    /**
     * Construct a prefixed connection without opening any transport.
     */
    protected function connection(): Connection
    {
        $config = ['name' => 'analytics', 'driver' => 'clickhouse', 'database' => 'analytics', 'prefix' => 'app_', 'host' => 'not-opened.invalid', 'username' => 'default', 'password' => ''];
        $connection = new Connection($config, new EndpointSelector($config, new ConfigurationUrlParser), new RequestCompiler(new SqlLexer, new BinaryJsonEncoder), new BinaryJsonDecoder, new ValueDecoder);
        $connection->useDefaultSchemaGrammar();

        return $connection;
    }
}
