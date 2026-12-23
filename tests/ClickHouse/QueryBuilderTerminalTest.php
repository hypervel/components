<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\Grammar;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

class QueryBuilderTerminalTest extends TestCase
{
    use VerifiesDoubles;

    public function testExplainKeepsBindingsRoutingOptionsAndBeforeQueryChanges(): void
    {
        $builder = $this->builder()->from('events')->where('id', 42);
        $builder->beforeQuery(static fn (Builder $query): Builder => $query->select('id')->queryId('explain-id')->timeout(3)->useWritePdo()->settings(['max_threads' => 2]));
        $rows = new Collection([(object) ['explain' => "SELECT id\nFROM events"]]);
        $builder->connection->expects('selectResult')->with(
            'explain SYNTAX oneline = 0 select `id` from `events` where `id` = ?',
            [42],
            false,
            Argument::satisfies(static fn (QueryOptions $options): bool => $options->queryId === 'explain-id' && $options->timeout === 3
                && $options->settings === ['max_threads' => 2, 'explain_syntax_single_record' => 1]),
        )->returns(new Result($rows, [], 'explain-id'));

        $this->assertSame($rows, $builder->explain(' syntax ', ['oneline' => false]));
    }

    #[DataProvider('invalidExplanations')]
    public function testInvalidExplanationSyntaxIsRejected(string $mode, array $options): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->builder()->from('events')->explain($mode, $options);
    }

    /**
     * Cover statement-incompatible modes and nonliteral option syntax.
     */
    public static function invalidExplanations(): iterable
    {
        yield ['PLAN; SELECT', []];
        yield ['TABLE OVERRIDE', []];
        yield ['PLAN', ['indexes; select' => 1]];
        yield ['PLAN', ['indexes' => '1']];
        yield ['PLAN', ['indexes' => []]];
        yield ['PLAN', [1]];
    }

    public function testDeleteByIdOnARawTableUsesTheUnqualifiedColumn(): void
    {
        $builder = $this->builder()->fromRaw('`analytics`.`events`');
        $builder->connection->expects('statementResult')->with(
            'delete from `analytics`.`events` where `id` = ?',
            [42],
            Argument::any(),
        )->returns(new Result(new Collection, [], 'delete-id'));

        $this->assertSame(0, $builder->delete(42));
    }

    public function testTruncateKeepsClusterAndOptionsButDoesNotBecomeAFilteredDelete(): void
    {
        $builder = $this->builder()->from('initial')->where('id', 42);
        $builder->beforeQuery(static fn (Builder $query): Builder => $query->from('events')->onCluster('tenant`cluster')->queryId('truncate-id')->settings(['max_threads' => 2]));
        $builder->connection->expects('statementResult')->with(
            'truncate table `events` on cluster `tenant``cluster`',
            [],
            Argument::satisfies(static fn (QueryOptions $options): bool => $options->queryId === 'truncate-id'
                && $options->settings === ['max_threads' => 2] + Connection::DDL_COMPLETION_SETTINGS + ['alter_sync' => 2]),
        )->returns(new Result(new Collection, [], 'truncate-id'));
        $builder->truncate();
        $this->assertSame([42], $builder->getBindings());
    }

    public function testTruncateRejectsPartitionTargetingWithoutSilentlyEmptyingTheTable(): void
    {
        $this->expectException(LogicException::class);
        $this->builder()->from('events')->inPartition(0)->truncate();
    }

    #[DataProvider('unsupportedPersistence')]
    public function testUnsupportedPersistenceFailsBeforeDatabaseWork(string $method, array $arguments): void
    {
        $builder = $this->builder()->from('events');
        $builder->connection->expects('selectResult')->never();
        $builder->connection->expects('insertBatch')->never();
        $builder->connection->expects('affectingStatement')->never();
        $builder->connection->expects('selectFromWriteConnection')->never();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ClickHouse');

        $builder->{$method}(...$arguments);
    }

    public static function unsupportedPersistence(): iterable
    {
        yield ['updateOrInsert', [['id' => 'event'], ['name' => 'event']]];
        yield ['upsert', [[['id' => 'event']], ['id']]];
        yield ['insertGetId', [['name' => 'event']]];
        yield ['insertOrIgnore', [[['id' => 'event']]]];
        yield ['insertOrIgnoreReturning', [[['id' => 'event']]]];
        yield ['insertReturning', [[['id' => 'event']]]];
        yield ['insertOrIgnoreUsing', [['id'], 'select id from source']];
    }

    public function testEmptyIgnoredInsertsRetainTheirNativeNoOpBehavior(): void
    {
        $builder = $this->builder()->from('events');

        $this->assertSame(0, $builder->insertOrIgnore([]));
        $this->assertTrue($builder->insertOrIgnoreReturning([])->isEmpty());
    }

    public function testExpressionInsertsBindTheValuesOfEveryRowInOrder(): void
    {
        $builder = $this->builder()->from('events');
        $builder->connection->expects('insertResult')->with(
            'insert into `events` (`01`, `1`, `created_at`, `id`, `name`) values (?, ?, now(), ?, ?), (?, ?, now(), ?, ?)',
            ['b', 'a', 1, 'first', 'd', 'c', 2, 'second'],
            QueryOptions::make(),
        )->returns(new Result(new Collection, [], 'insert'));

        $this->assertTrue($builder->insert([
            ['id' => 1, 'name' => 'first', 'created_at' => new Expression('now()'), '1' => 'a', '01' => 'b'],
            ['name' => 'second', 'created_at' => new Expression('now()'), 'id' => 2, '01' => 'd', '1' => 'c'],
        ]));
    }

    /**
     * Build a real grammar and query with only the execution boundary mocked.
     */
    protected function builder(): Builder
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getDatabaseName')->returns('analytics');

        return new Builder($connection, new Grammar($connection), new Processor);
    }
}
