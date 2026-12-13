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
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Schema\Builder;
use Hypervel\ClickHouse\Schema\Grammar;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;

class SchemaPartitionTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('commands')]
    public function testCommandsBindPartitionsAndQuoteTheirStructuralArguments(string $method, array $arguments, string $command): void
    {
        $config = ['name' => 'analytics', 'driver' => 'clickhouse', 'database' => 'analytics', 'host' => 'not-opened.invalid', 'username' => 'default', 'password' => '', 'cluster' => 'configured'];
        $connection = Double::for(new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder,
        ))->passthru();
        $connection->setTablePrefix('app_');
        $connection->useDefaultSchemaGrammar();
        $connection->expects('statementResult')->with(
            'alter table `tenant`.`app_events` on cluster `selected` ' . $command,
            [0],
            Argument::satisfies(static fn (QueryOptions $options): bool => $options->timeout === 30
                && $options->settings === ['alter_sync' => 2, ...Connection::DDL_COMPLETION_SETTINGS]),
        )->returns(new Result(new Collection, [], 'partition'));

        (new Builder($connection))->onCluster('selected')->timeout(30)->{$method}('tenant.events', 0, ...$arguments);
    }

    /**
     * Provide each native partition command and its structural arguments.
     */
    public static function commands(): iterable
    {
        yield ['attachPartition', [], 'attach partition ?'];
        yield ['attachPartition', ['other.events'], 'attach partition ? from `other`.`app_events`'];
        yield ['detachPartition', [], 'detach partition ?'];
        yield ['dropPartition', [], 'drop partition ?'];
        yield ['replacePartition', ['other.events'], 'replace partition ? from `other`.`app_events`'];
        yield ['movePartitionToTable', ['other.events'], 'move partition ? to table `other`.`app_events`'];
        yield ['movePartitionToDisk', ["fast'disk"], "move partition ? to disk 'fast\\'disk'"];
        yield ['movePartitionToVolume', ['cold\volume'], "move partition ? to volume 'cold\\\\volume'"];
        yield ['fetchPartition', ["/clickhouse/tenant's/table"], "fetch partition ? from '/clickhouse/tenant\\'s/table'"];
        yield ['freezePartition', [], 'freeze partition ?'];
        yield ['freezePartition', ["owner's backup"], "freeze partition ? with name 'owner\\'s backup'"];
        yield ['unfreezePartition', ["owner's backup"], "unfreeze partition ? with name 'owner\\'s backup'"];
    }

    #[DataProvider('partitionValues')]
    public function testPartitionShapesKeepTheirExactBindingOrder(mixed $partition, string $sql, array $bindings): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getConfig')->with('cluster')->returns('configured');
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getSchemaGrammar')->returns(new Grammar($connection));
        $connection->expects('statementResult')->with(
            'alter table `events` detach partition ' . $sql,
            $bindings,
            Argument::type(QueryOptions::class),
        )->returns(new Result(new Collection, [], 'partition'));

        (new Builder($connection))->withoutCluster()->detachPartition('events', $partition);
    }

    /**
     * Provide exact IDs, tuples, and expressions through the shared compiler.
     */
    public static function partitionValues(): iterable
    {
        yield [Partition::id('0'), 'id ?', ['0']];
        yield [[202609, 'tenant'], 'tuple(?, ?)', [202609, 'tenant']];
        yield [[new Expression('toUInt64(202609)'), 'tenant'], 'tuple(toUInt64(202609), ?)', ['tenant']];
        yield [Partition::expression(new Expression('tuple(202609, 42)')), 'tuple(202609, 42)', []];
    }
}
