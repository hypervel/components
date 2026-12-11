<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Partition;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\Query\Expression;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;

class SchemaAdministrationTest extends TestCase
{
    #[DataProvider('optimizeOptions')]
    public function testOptimizePreservesPartitionBindingsAndExplicitMergeOptions(array $options, string $tail, array $bindings): void
    {
        $connection = $this->connection();
        $executed = [];
        $connection->beforeExecuting(static function (string $sql, array $bindings) use (&$executed): void {
            $executed[] = [$sql, $bindings];
        });
        $logs = $connection->pretend(fn () => $connection->getSchemaBuilder()->optimize('tenant.events', ...$options));

        $this->assertSame([['optimize table `tenant`.`app_events` on cluster `analytics``cluster`' . $tail, $bindings]], $executed);
        $this->assertCount(1, $logs);
        $this->assertFalse($connection->hasModifiedRecords());
    }

    /**
     * Cover native merge and partition combinations without forcing FINAL by default.
     */
    public static function optimizeOptions(): iterable
    {
        yield 'defaults' => [[], '', []];
        yield 'zero partition' => [['partition' => 0], ' partition ?', [0]];
        yield 'tuple' => [['partition' => [1, 'tenant']], ' partition tuple(?, ?)', [1, 'tenant']];
        yield 'id' => [['partition' => Partition::id('0')], ' partition id ?', ['0']];
        yield 'expression' => [['partition' => new Expression('tuple(1, 2)')], ' partition tuple(1, 2)', []];
        yield 'final' => [['final' => true], ' final', []];
        yield 'deduplicate' => [['deduplicate' => true], ' deduplicate', []];
        yield 'columns' => [['deduplicate' => ['tenant.id', 'value`key']], ' deduplicate by `tenant.id`, `value``key`', []];
        yield 'wildcard' => [['deduplicate' => ['*']], ' deduplicate by *', []];
        yield 'raw columns' => [['deduplicate' => new Expression('* EXCEPT value')], ' deduplicate by * EXCEPT value', []];
        yield 'cleanup' => [['final' => true, 'cleanup' => true], ' final cleanup', []];
        yield 'partition final deduplication' => [['partition' => 0, 'final' => true, 'deduplicate' => ['id', 'period']], ' partition ? final deduplicate by `id`, `period`', [0]];
    }

    public function testNamedCollectionCommandsQuoteWholeNamesKeysAndScalarValues(): void
    {
        $connection = $this->connection();
        $logs = $connection->pretend(function () use ($connection): void {
            $schema = $connection->getSchemaBuilder();
            $schema->createNamedCollection('tenant.collection', ['host`name' => "owner's host", 'port' => 0, 'ratio' => 0.5, 'enabled' => false]);
            $schema->alterNamedCollection('tenant.collection', ['nested.key' => '0'], ['host`name', 'port']);
            $schema->alterNamedCollection('tenant.collection', [], ['ratio']);
            $schema->alterNamedCollection('tenant.collection', ['enabled' => true]);
            $schema->withoutCluster()->dropNamedCollection('tenant.collection');
        });

        $this->assertSame([
            "create named collection `tenant.collection` on cluster `analytics``cluster` as `host``name` = 'owner\\'s host', `port` = 0, `ratio` = 0.5, `enabled` = 0",
            "alter named collection `tenant.collection` on cluster `analytics``cluster` set `nested.key` = '0' delete `host``name`, `port`",
            'alter named collection `tenant.collection` on cluster `analytics``cluster` delete `ratio`',
            'alter named collection `tenant.collection` on cluster `analytics``cluster` set `enabled` = 1',
            'drop named collection `tenant.collection`',
        ], array_column($logs, 'query'));
        $this->assertSame([[], [], [], [], []], array_column($logs, 'bindings'));
    }

    #[DataProvider('emptyOperations')]
    public function testEmptyNativeArgumentsFailBeforeExecution(string $method, array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->connection()->getSchemaBuilder()->{$method}(...$arguments);
    }

    /**
     * Provide empty lists that would otherwise produce incomplete SQL.
     */
    public static function emptyOperations(): iterable
    {
        yield 'create' => ['createNamedCollection', ['collection', []]];
        yield 'alter' => ['alterNamedCollection', ['collection', []]];
        yield 'deduplicate' => ['optimize', ['events', 'deduplicate' => []]];
    }

    public function testDropSkipIndexRetainsSchemaPrefixAndLiteralIndexName(): void
    {
        $connection = $this->connection();
        $logs = $connection->pretend(fn () => $connection->getSchemaBuilder()->table(
            'tenant.events',
            fn (Blueprint $table) => $table->dropSkipIndex('nested.index`name'),
        ));

        $this->assertSame('alter table `tenant`.`app_events` on cluster `analytics``cluster` drop index `nested.index``name`', $logs[0]['query']);
    }

    /**
     * Build real schema execution without opening a transport.
     */
    protected function connection(): Connection
    {
        $config = ['name' => 'analytics', 'driver' => 'clickhouse', 'database' => 'analytics', 'host' => 'not-opened.invalid', 'username' => 'default', 'password' => '', 'cluster' => 'analytics`cluster'];
        $connection = new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder,
        );
        $connection->setTablePrefix('app_');
        $connection->useDefaultSchemaGrammar();

        return $connection;
    }
}
