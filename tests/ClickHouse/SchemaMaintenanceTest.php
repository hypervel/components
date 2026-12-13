<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Mutations\MutationSync;
use Hypervel\ClickHouse\Partition;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Schema\Builder;
use Hypervel\ClickHouse\Schema\Grammar;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;

class SchemaMaintenanceTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('partitions')]
    public function testMaintenancePreservesPartitionBindingsAndQuotedNames(mixed $partition, string $clause, array $bindings): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getConfig')->with('cluster')->returns('analytics`cluster');
        $connection->allows('getTablePrefix')->returns('app_');
        $connection->allows('getSchemaGrammar')->returns(new Grammar($connection));
        $connection->allows('pretending')->returns(false);
        $sql = 'alter table `tenant`.`app_events` on cluster `analytics``cluster` materialize index `nested``index`' . $clause;
        $connection->expects('statementResult')->with($sql, $bindings, Argument::satisfies(
            static fn (QueryOptions $options): bool => $options->timeout === 30
                && $options->settings === ['mutations_sync' => 2, ...Connection::DDL_COMPLETION_SETTINGS],
        ))->returns(new Result(new Collection, [], 'maintenance'));

        $result = (new Builder($connection))->timeout(30)->materializeSkipIndex('tenant.events', 'nested`index', $partition);

        $this->assertSame($sql, $result->command());
        $this->assertSame('maintenance', $result->queryId());
        $this->assertSame(MutationSync::AllReplicas, $result->synchronization());
        $this->assertTrue($result->acknowledged());
        $this->assertTrue($result->waited());
    }

    /**
     * Provide the native partition forms without flattening composite members.
     */
    public static function partitions(): iterable
    {
        yield 'whole table' => [null, '', []];
        yield 'zero' => [0, ' in partition ?', [0]];
        yield 'scalar' => [202609, ' in partition ?', [202609]];
        yield 'tuple' => [[202609, 'tenant'], ' in partition tuple(?, ?)', [202609, 'tenant']];
        yield 'tuple expression' => [[new Expression('toUInt64(42)'), 'tenant'], ' in partition tuple(toUInt64(42), ?)', ['tenant']];
        yield 'id' => [Partition::id('202609'), ' in partition id ?', ['202609']];
        yield 'expression' => [Partition::expression(new Expression('tuple(202609, 42)')), ' in partition tuple(202609, 42)', []];
    }

    #[DataProvider('operations')]
    public function testEachMaintenanceCommandOwnsOnlyItsNativeSyncSetting(string $method, string $operation, string $setting, MutationSync $sync): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getConfig')->with('cluster')->returns('configured');
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getSchemaGrammar')->returns(new Grammar($connection));
        $connection->allows('pretending')->returns(true);
        $sql = 'alter table `events` ' . $operation . ' `lookup`';
        $connection->expects('statementResult')->with($sql, [], Argument::satisfies(
            static fn (QueryOptions $options): bool => $options->timeout === null
                && $options->settings === [$setting => $sync->value, ...Connection::DDL_COMPLETION_SETTINGS],
        ))->returns(new Result(new Collection, [], 'pretended'));

        $result = (new Builder($connection))->withoutCluster()->{$method}('events', 'lookup', sync: $sync);

        $this->assertSame($sql, $result->command());
        $this->assertSame($sync, $result->synchronization());
        $this->assertFalse($result->acknowledged());
        $this->assertFalse($result->waited());
    }

    /**
     * Cover the two server execution paths with every explicit synchronization value.
     */
    public static function operations(): iterable
    {
        foreach ([
            'materializeSkipIndex' => ['materialize index', 'mutations_sync'],
            'clearSkipIndex' => ['clear index', 'alter_sync'],
            'materializeProjection' => ['materialize projection', 'mutations_sync'],
            'clearProjection' => ['clear projection', 'alter_sync'],
        ] as $method => [$operation, $setting]) {
            foreach (MutationSync::cases() as $sync) {
                yield $method . ' ' . $sync->name => [$method, $operation, $setting, $sync];
            }
        }
    }
}
