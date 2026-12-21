<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\ClickHouse\Query\Progress;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\Query\Grammars\Grammar;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;

class QueryBuilderOptionsTest extends TestCase
{
    use VerifiesDoubles;

    public function testOptionsStayOutOfSqlAndBindings(): void
    {
        $callback = static function (Progress $progress): void {};
        $table = ExternalTable::fromRows('targets', ['id' => Type::uint64()], [['id' => 42]]);
        $builder = $this->builder()->from('events')->where('tags', ['api'])
            ->settings(['max_threads' => 2])->settings(['max_threads' => 4])
            ->queryId('events-query')->timeout(5)->onProgress($callback)
            ->retryOnConnectionLoss(false)->externalTable($table)->allowStreamLikeDirectSelect()->compressUploads(false);
        $options = $builder->getQueryOptions();

        $this->assertSame('select * from "events" where "tags" = ?', $builder->toSql());
        $this->assertSame([['api']], $builder->getBindings());
        $this->assertSame(['max_threads' => 4], $options->settings);
        $this->assertSame('events-query', $options->queryId);
        $this->assertSame(5, $options->timeout);
        $this->assertSame($callback, $options->progress);
        $this->assertFalse($options->retryOnConnectionLoss);
        $this->assertSame([$table], $options->externalTables);
        $this->assertTrue($options->allowStreamLikeDirectSelect);
        $this->assertFalse($options->compressUploads);
    }

    public function testClonesKeepIndependentOptionsAndFreshQueriesUseDefaults(): void
    {
        $builder = $this->builder()->queryId('original')->settings(['max_threads' => 2])->timeout(5)->compressUploads(false);
        $clone = clone $builder;
        $clone->queryId(null)->settings(['max_threads' => 4])->timeout(null)->compressUploads();

        $this->assertSame('original', $builder->getQueryOptions()->queryId);
        $this->assertSame(['max_threads' => 2], $builder->getQueryOptions()->settings);
        $this->assertSame(5, $builder->getQueryOptions()->timeout);
        $this->assertNull($clone->getQueryOptions()->queryId);
        $this->assertSame(['max_threads' => 4], $clone->getQueryOptions()->settings);
        $this->assertNull($clone->getQueryOptions()->timeout);
        $this->assertFalse($builder->getQueryOptions()->compressUploads);
        $this->assertTrue($clone->getQueryOptions()->compressUploads);
        $this->assertEquals(QueryOptions::make(), $builder->newQuery()->getQueryOptions());
    }

    #[DataProvider('requestOptions')]
    public function testEmbeddedQueriesRejectRequestOptions(Closure $configure): void
    {
        $outer = $this->builder();
        $inner = $outer->newQuery()->from('events');
        $configure($inner);

        $this->expectException(InvalidArgumentException::class);
        $outer->fromSub($inner, 'events');
    }

    /**
     * Cover each non-default request option at the common embedding boundary.
     */
    public static function requestOptions(): iterable
    {
        yield 'settings' => [static fn (Builder $query) => $query->settings(['max_threads' => 2])];
        yield 'callback settings' => [static fn (Builder $query) => $query->beforeQuery(
            static fn (Builder $query) => $query->settings(['max_threads' => 2])
        )];
        yield 'query ID' => [static fn (Builder $query) => $query->queryId('inner')];
        yield 'timeout' => [static fn (Builder $query) => $query->timeout(1)];
        yield 'progress' => [static fn (Builder $query) => $query->onProgress(static function (Progress $progress): void {})];
        yield 'retry' => [static fn (Builder $query) => $query->retryOnConnectionLoss(false)];
        yield 'external table' => [static fn (Builder $query) => $query->externalTable(
            ExternalTable::fromRows('targets', ['id' => Type::uint64()], [])
        )];
        yield 'stream engine' => [static fn (Builder $query) => $query->allowStreamLikeDirectSelect()];
        yield 'compression' => [static fn (Builder $query) => $query->compressUploads(false)];
    }

    public function testLaterChildOptionsDoNotChangeOuterOptions(): void
    {
        $outer = $this->builder()->settings(['max_threads' => 4]);
        $inner = $outer->newQuery()->from('events')->where('tags', ['api']);
        $outer->fromSub($inner, 'events');
        $inner->settings(['max_threads' => 2])->queryId('child');

        $this->assertSame(['max_threads' => 4], $outer->getQueryOptions()->settings);
        $this->assertNull($outer->getQueryOptions()->queryId);
        $this->assertSame([['api']], $outer->getBindings());
    }

    public function testNullSafePredicatesPreserveCompositeValues(): void
    {
        $builder = $this->builder()->from('events')
            ->whereNullSafeEquals('tags', ['api'])
            ->orWhere('labels', '<=>', ['region' => 'eu']);

        $this->assertSame(
            'select * from "events" where "tags" is not distinct from ? or "labels" is not distinct from ?',
            $builder->toSql(),
        );
        $this->assertSame([['api'], ['region' => 'eu']], $builder->getBindings());
    }

    public function testClusterSelectionUsesTheDefaultOrExplicitNameAndCanBeCleared(): void
    {
        $builder = $this->builder();
        $builder->connection->expects('getConfig')->with('cluster')->returns('default_cluster');

        $this->assertSame($builder, $builder->onCluster());
        $this->assertSame('default_cluster', $builder->cluster);
        $this->assertSame('0', $builder->onCluster('0')->cluster);
        $this->assertNull($builder->withoutCluster()->cluster);
    }

    public function testMissingDefaultClusterRejectsWithoutChangingTheExistingSelection(): void
    {
        $builder = $this->builder()->onCluster('selected');
        $builder->connection->expects('getConfig')->with('cluster')->returns(null);

        try {
            $builder->onCluster();
            $this->fail('An explicit cluster request must not silently become local execution.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('No ClickHouse cluster is configured for this connection.', $exception->getMessage());
            $this->assertSame('selected', $builder->cluster);
        }
    }

    public function testEmptyInsertDoesNotExecuteOrInvokeQueryCallbacks(): void
    {
        $builder = $this->builder()->beforeQuery(static function (): never {
            throw new InvalidArgumentException('An empty insert must not execute.');
        });

        $this->assertTrue($builder->insert([]));
    }

    /**
     * Build a real query without requiring an external database.
     */
    protected function builder(): Builder
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getDatabaseName')->returns('analytics');

        return new Builder($connection, new Grammar($connection), new Processor);
    }
}
