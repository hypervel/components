<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Mutations\MutationSync;
use Hypervel\ClickHouse\Partition;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\Grammar;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

class MutationTest extends TestCase
{
    use VerifiesDoubles;

    public function testUpdateRetainsCompositeOperandsSubqueriesPartitionAndHookOptions(): void
    {
        $query = $this->builder()->from('events')->where('tags', ['old']);
        $query->beforeQuery(static fn (Builder $query): Builder => $query->onCluster('cluster`one')->inPartition([0, 'web'])->queryId('mutation-id')->timeout(4)->settings(['mutations_sync' => 0]));
        $subquery = $query->newQuery()->selectRaw('length(?)', [['first', 'second']]);
        $sql = 'alter table `events` on cluster `cluster``one` update `tags` = ?, `score` = (select length(?)) in partition tuple(?, ?) where `tags` = ?';
        $query->connection->expects('statementResult')->with(
            $sql,
            [['new'], ['first', 'second'], 0, 'web', ['old']],
            Argument::satisfies(static fn (QueryOptions $options): bool => $options->queryId === 'mutation-id' && $options->timeout === 4
                && $options->settings === ['mutations_sync' => 2] + Connection::DDL_COMPLETION_SETTINGS),
        )->returns(new Result(new Collection, [], 'mutation-id'));
        $result = $query->updateMutation(['tags' => new Collection(['new']), 'score' => $subquery]);
        $this->assertSame('mutation-id', $result->queryId());
        $this->assertSame($sql, $result->command());
        $this->assertSame(MutationSync::AllReplicas, $result->synchronization());
        $this->assertTrue($result->acknowledged());
        $this->assertTrue($result->waited());
        $this->assertSame([['old']], $query->getBindings());
    }

    #[DataProvider('synchronizations')]
    public function testDeleteRetainsEveryNativeSynchronizationValue(MutationSync $sync): void
    {
        $query = $this->builder()->from('events')->inPartition(Partition::id('0'));
        $query->connection->expects('statementResult')->with(
            'alter table `events` delete in partition id ? where 1',
            ['0'],
            Argument::satisfies(static fn (QueryOptions $options): bool => $options->settings === Connection::DDL_COMPLETION_SETTINGS + ['mutations_sync' => $sync->value]),
        )->returns(new Result(new Collection, [], 'query-id'));
        $result = $query->deleteMutation($sync);
        $this->assertSame($sync, $result->synchronization());
        $this->assertSame($sync !== MutationSync::Async, $result->waited());
        $this->assertTrue($result->acknowledged());
    }

    /**
     * Exercise the native synchronization values without invented policies.
     */
    public static function synchronizations(): iterable
    {
        foreach (MutationSync::cases() as $sync) {
            yield $sync->name => [$sync];
        }
    }

    public function testPartitionExpressionsRemainInlineAndPretendDoesNotClaimAcknowledgement(): void
    {
        $query = $this->builder(pretending: true)->from('events')->inPartition(Partition::expression(new Expression('tuple(2026, 9)')));
        $query->connection->expects('statementResult')->with('alter table `events` update `score` = score + 1 in partition tuple(2026, 9) where 1', [], Argument::type(QueryOptions::class))
            ->returns(new Result(new Collection, [], 'pretend-id'));
        $result = $query->updateMutation(['score' => new Expression('score + 1')]);
        $this->assertFalse($result->acknowledged());
        $this->assertFalse($result->waited());
    }

    public function testOrdinaryZeroPartitionIsAValueAndAbsentPartitionHasNoBinding(): void
    {
        $query = $this->builder()->from('events')->inPartition(0);
        $grammar = $query->getGrammar();
        $this->assertSame('alter table `events` delete in partition ? where 1', $grammar->compileDeleteMutation($query));
        $this->assertSame([0], $grammar->prepareBindingsForMutation($query));
        $query->inPartition(null);
        $this->assertSame('alter table `events` delete where 1', $grammar->compileDeleteMutation($query));
        $this->assertSame([], $grammar->prepareBindingsForMutation($query));
    }

    public function testUnsupportedMutationClausesFailBeforeExecution(): void
    {
        $this->expectException(LogicException::class);
        $this->builder()->from('events')->orderBy('id')->deleteMutation();
    }

    /**
     * Use real query compilation with only statement execution mocked.
     */
    protected function builder(bool $pretending = false): Builder
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getDatabaseName')->returns('analytics');
        $connection->allows('pretending')->returns($pretending);

        return new Builder($connection, new Grammar($connection), new Processor);
    }
}
