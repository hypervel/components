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
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;

class SchemaTruncationTest extends TestCase
{
    use VerifiesDoubles;

    public function testSelectedIdentitiesOrderAndSchemaPolicyArePreserved(): void
    {
        $connection = Double::for($this->connection())->passthru();
        $tables = ['other.db.table`name', 'analytics..inner_id.uuid', 'analytics.missing'];
        $sql = "select database, name, engine, has_own_data, total_rows from system.tables where not is_temporary and concat(database, '.', name) in ?";
        $this->assertSame($sql, $connection->getSchemaGrammar()->compileTruncationTables());
        $connection->expects('selectResult')->with($sql, [$tables], false, Argument::satisfies(
            static fn (QueryOptions $options): bool => $options->retryOnConnectionLoss === false && $options->timeout === 5
        ))->returns($this->queryResult([
            $this->row('.inner_id.uuid'),
            $this->row('table`name', database: 'other.db'),
        ]));

        foreach (['`other.db`.`table``name`', '`analytics`.`.inner_id.uuid`'] as $identity) {
            $connection->expects('statementResult')->ordered()->with(
                'truncate table ' . $identity . ' on cluster `cluster``name`',
                [],
                Argument::satisfies(static fn (QueryOptions $options): bool => $options->timeout === 5
                    && $options->settings === ['alter_sync' => 2, ...Connection::DDL_COMPLETION_SETTINGS]),
            )->returns($this->queryResult([]));
        }

        (new Builder($connection))->onCluster('cluster`name')->timeout(5)->truncateTables($tables);
        $this->assertSame('app_', $connection->getTablePrefix());
    }

    #[DataProvider('storagePolicies')]
    public function testOwnershipAndKnownEmptyTables(string $engine, int $owned, ?string $rows, bool $truncate): void
    {
        $connection = Double::for($this->connection())->passthru();
        $connection->expects('selectResult')->with(
            $connection->getSchemaGrammar()->compileTruncationTables(),
            [['analytics.table']],
            false,
            Argument::type(QueryOptions::class),
        )->returns($this->queryResult([$this->row('table', $engine, $owned, $rows)]));

        if ($truncate) {
            $connection->expects('statementResult')->with('truncate table `analytics`.`table`', [], Argument::type(QueryOptions::class))->returns($this->queryResult([]));
        } else {
            $connection->expects('statementResult')->never();
        }

        (new Builder($connection))->truncateTables(['analytics.table']);
    }

    /**
     * Exercise ownership without maintaining a second native engine catalogue.
     */
    public static function storagePolicies(): iterable
    {
        foreach (['MergeTree', 'Log', 'Set', 'Join', 'EmbeddedRocksDB', 'File', 'Distributed', 'FutureOwnedEngine'] as $engine) {
            yield $engine . ' owned' => [$engine, 1, null, true];
        }

        foreach (['Memory', 'KeeperMap'] as $engine) {
            yield $engine => [$engine, 0, '2', true];
        }

        foreach (['Null', 'Merge', 'Redis', 'S3', 'Kafka', 'Alias', 'File', 'Distributed', 'FutureExternalEngine'] as $engine) {
            yield $engine . ' not owned' => [$engine, 0, null, false];
        }

        yield 'known empty disk storage' => ['MergeTree', 1, '0', false];
        yield 'known empty memory' => ['Memory', 0, '0', false];
        yield 'unknown memory count' => ['Memory', 0, null, true];
        yield 'nonempty disk storage' => ['MergeTree', 1, '3', true];
    }

    public function testEmptyAndMissingSelectionsNeedNoWrites(): void
    {
        $connection = Double::for($this->connection())->passthru();
        $connection->expects('statementResult')->never();
        $connection->expects('selectResult')->with(
            $connection->getSchemaGrammar()->compileTruncationTables(),
            [['analytics.missing']],
            false,
            Argument::type(QueryOptions::class),
        )->returns($this->queryResult([]));
        $schema = new Builder($connection);
        $schema->truncateTables([]);
        $schema->truncateTables(['analytics.missing']);
    }

    public function testAmbiguousQualifiedNamesRejectBeforeAnyWrite(): void
    {
        $connection = Double::for($this->connection())->passthru();
        $connection->expects('statementResult')->never();
        $connection->expects('selectResult')->returns($this->queryResult([
            $this->row('first'),
            $this->row('b.c', database: 'a'),
            $this->row('c', database: 'a.b'),
        ]));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Selected table [a.b.c] matches more than one database/table identity.');
        (new Builder($connection))->truncateTables(['analytics.first', 'a.b.c']);
    }

    public function testBufferRejectsEvenWhenItsMetadataReportsZeroRows(): void
    {
        $connection = Double::for($this->connection())->passthru();
        $connection->expects('statementResult')->never();
        $connection->expects('selectResult')->returns($this->queryResult([$this->row('buffer', 'Buffer', 0, '0')]));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ClickHouse cannot truncate Buffer table [analytics.buffer]. Exclude it with exceptTables');
        (new Builder($connection))->truncateTables(['analytics.buffer']);
    }

    public function testNativeFailureStopsTheSequenceWithoutRetryOrWrapping(): void
    {
        $connection = Double::for($this->connection())->passthru();
        $connection->expects('selectResult')->returns($this->queryResult([
            $this->row('one', 'FutureOwnedEngine'), $this->row('two'),
        ]));
        $failure = new RuntimeException('native truncate not supported');
        $connection->expects('statementResult')->with('truncate table `analytics`.`one`', [], Argument::type(QueryOptions::class))->throws($failure);
        $this->expectExceptionObject($failure);
        (new Builder($connection))->truncateTables(['analytics.one', 'analytics.two']);
    }

    /**
     * Supply the native types returned by the package's result decoder.
     */
    protected function row(string $name, string $engine = 'MergeTree', int $owned = 1, ?string $rows = null, string $database = 'analytics'): stdClass
    {
        return (object) ['database' => $database, 'name' => $name, 'engine' => $engine, 'has_own_data' => $owned, 'total_rows' => $rows];
    }

    /**
     * Build a buffered result for metadata and completed statements.
     */
    protected function queryResult(array $rows): Result
    {
        return new Result(new Collection($rows), [], 'truncate');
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
