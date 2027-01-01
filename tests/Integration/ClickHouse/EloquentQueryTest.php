<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Eloquent\Builder;
use Hypervel\ClickHouse\Eloquent\Model;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\Database\Eloquent\Attributes\Scope;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Iteration;
use Hypervel\Support\Str;

use function array_push;
use function count;
use function strtolower;

class EloquentQueryTest extends TestCase
{
    public function testScopesPaginationAndIterationUseTheNativeModelPipeline(): void
    {
        $connection = ClickHouse::connection();
        $table = 'eloquent_reads_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id String, tenant String, value Int64, active Bool) ENGINE = MergeTree ORDER BY (tenant, id)");
            $model = (new QueryableClickHouseEvent)->setTable($table);
            $model->newQuery()->insert([
                ['id' => 'a', 'tenant' => 'one', 'value' => 1, 'active' => true],
                ['id' => 'b', 'tenant' => 'one', 'value' => 2, 'active' => true],
                ['id' => 'c', 'tenant' => 'one', 'value' => 3, 'active' => true],
                ['id' => 'd', 'tenant' => 'one', 'value' => 4, 'active' => false],
                ['id' => 'e', 'tenant' => 'two', 'value' => 5, 'active' => true],
            ]);
            $query = $model->newQuery()->forTenant('one')->orderBy('id');
            $rows = $query->get();

            $this->assertInstanceOf(Collection::class, $rows);
            $this->assertSame(['a', 'b', 'c'], $rows->modelKeys());
            $this->assertInstanceOf(QueryableClickHouseEvent::class, $rows->first());
            $this->assertSame(4, $model->newQuery()->forTenant('one')->withoutGlobalScope('active')->count());
            $page = (clone $query)->paginate(2, page: 2);
            $this->assertSame(3, $page->total());
            $this->assertSame(['c'], $page->getCollection()->modelKeys());

            $union = fn (): Builder => $model->newQuery()->forTenant('one')->orderBy('id')->limit(2)
                ->unionAll($model->newQuery()->forTenant('two'))->orderBy('id')
                ->settings(['max_threads' => 2])->queryId('cursor-' . Str::uuid());
            $first = $union()->cursorPaginate(1);
            $second = $union()->cursorPaginate(1, cursor: $first->nextCursor());
            $third = $union()->cursorPaginate(1, cursor: $second->nextCursor());
            $this->assertSame(['a'], $first->getCollection()->modelKeys());
            $this->assertSame(['b'], $second->getCollection()->modelKeys());
            $this->assertSame(['e'], $third->getCollection()->modelKeys());

            $this->assertSame(6, (clone $query)->sum('value'));

            $chunks = [];
            (clone $query)->chunkById(2, function (Collection $rows) use (&$chunks): void {
                $this->assertInstanceOf(QueryableClickHouseEvent::class, $rows->first());
                $chunks[] = $rows->modelKeys();
            });
            $this->assertSame([['a', 'b'], ['c']], $chunks);
            $this->assertSame(['a', 'b', 'c'], (clone $query)->lazyById(2)->pluck('id')->all());
            $this->assertSame(['a', 'b', 'c'], (clone $query)->cursor()->pluck('id')->all());

            $ranked = $model->newQuery()->forTenant('one')
                ->selectRaw('*, row_number() OVER (PARTITION BY tenant ORDER BY id) AS position')
                ->withGlobalScope('ranked', static fn (Builder $query): Builder => $query->qualify('position', 2));
            $this->assertSame(['b'], (clone $ranked)->forPageAfterId(1, 'a')->get()->modelKeys());
            $rankedIds = [];
            $this->assertTrue((clone $ranked)->chunkById(1, function (Collection $rows) use (&$rankedIds): ?Iteration {
                array_push($rankedIds, ...$rows->modelKeys());

                return count($rankedIds) >= 2 ? Iteration::Stop : null;
            }));
            $this->assertSame(['b'], $rankedIds);

            $stream = (clone $query)->stream();
            $streamed = [];
            foreach ($stream as $event) {
                $this->assertInstanceOf(QueryableClickHouseEvent::class, $event);
                $streamed[] = $event->id;
            }
            $this->assertSame(['a', 'b', 'c'], $streamed);
            $this->assertTrue($stream->completed());
            $this->assertNotEmpty($stream->columns());

            $result = $model->newQuery()->forTenant('one')->selectRaw('tenant, sum(value) as total')->groupBy('tenant')->withTotals()->result();
            $this->assertInstanceOf(QueryableClickHouseEvent::class, $result->rows()->first());
            $this->assertSame(6, $result->rows()->first()->total);
            $this->assertSame(6, $result->totals()->total);
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }

    public function testSeparateInsertDestinationFeedsAMaterializedViewForEveryInsertPath(): void
    {
        $connection = ClickHouse::connection();
        $table = 'eloquent_ingestion_' . strtolower(Str::random(16));
        $grammar = $connection->getQueryGrammar();
        $read = $grammar->wrapIdentifier($table);
        $ingest = $grammar->wrapIdentifier($table . '_ingest');
        $view = $grammar->wrapIdentifier($table . '_view');

        try {
            $connection->statement("CREATE TABLE {$read} (id String, tenant String, value Int64, active Bool) ENGINE = MergeTree ORDER BY (tenant, id)");
            $connection->statement("CREATE TABLE {$ingest} AS {$read} ENGINE = Null");
            $connection->statement("CREATE MATERIALIZED VIEW {$view} TO {$read} AS SELECT * FROM {$ingest}");
            $model = (new QueryableClickHouseEvent)->setTable($table)->setInsertTable($table . '_ingest');
            $query = $model->newQuery();
            $created = $query->create(['id' => 'a', 'tenant' => 'one', 'value' => 1, 'active' => true]);

            $this->assertTrue($created->exists);
            $this->assertSame($table, $created->getTable());
            $this->assertSame($table . '_ingest', $created->getInsertTable());
            $this->assertSame('a', (clone $query)->firstOrFail()->id);
            $this->assertTrue($query->insert([['id' => 'b', 'tenant' => 'one', 'value' => 2, 'active' => true]]));
            $this->assertTrue($query->fillAndInsert([['id' => 'c', 'tenant' => 'one', 'value' => 3, 'active' => true]]));
            $inserted = $query->insertRows([['id' => 'd', 'tenant' => 'one', 'value' => 4, 'active' => true]]);
            $this->assertTrue($inserted->waited());
            $this->assertTrue($query->insertFormat(["e,one,5,true\n"], 'CSV', ['id', 'tenant', 'value', 'active'])->waited());
            // The native counter includes the source and materialized-view writes.
            $this->assertSame(2, $query->insertUsing(['id', 'tenant', 'value', 'active'], "select 'f', 'one', 6, true"));

            $this->assertSame($table, $query->getQuery()->from);
            $this->assertSame(['a', 'b', 'c', 'd', 'e', 'f'], $query->orderBy('id')->get()->modelKeys());
            $this->assertSame(0, $connection->table($table . '_ingest')->count());
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$view} SYNC");
            $connection->statement("DROP TABLE IF EXISTS {$ingest} SYNC");
            $connection->statement("DROP TABLE IF EXISTS {$read} SYNC");
        }
    }

    public function testScopesIsolatePrewhereAndQualifyOrConditions(): void
    {
        $connection = ClickHouse::connection();
        $table = 'eloquent_scopes_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id String, tenant String, value Int64, active Bool) ENGINE = MergeTree ORDER BY (tenant, id)");
            $model = (new QueryableClickHouseEvent)->setTable($table);
            $model->newQuery()->insert([
                ['id' => 'a', 'tenant' => 'one', 'value' => 1, 'active' => true],
                ['id' => 'b', 'tenant' => 'one', 'value' => 2, 'active' => true],
                ['id' => 'c', 'tenant' => 'one', 'value' => 3, 'active' => true],
                ['id' => 'd', 'tenant' => 'two', 'value' => 2, 'active' => true],
            ]);

            $ids = $model->newQuery()
                ->prewhere('tenant', 'one')
                ->forValues(1, 2)
                ->orderBy('id')
                ->pluck('id')
                ->all();
            $this->assertSame(['a', 'b'], $ids);

            $qualified = $model->newQuery()
                ->selectRaw('*, row_number() OVER (PARTITION BY tenant ORDER BY id) AS position')
                ->qualify('tenant', 'one')
                ->forPositions(1, 2)
                ->orderBy('id')
                ->pluck('id')
                ->all();
            $this->assertSame(['a', 'b'], $qualified);
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }
}

class QueryableClickHouseEvent extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    protected static function booted(): void
    {
        static::addGlobalScope('active', static fn (Builder $query) => $query->where('active', true));
    }

    #[Scope]
    protected function forTenant(Builder $query, string $tenant): void
    {
        $query->where('tenant', $tenant);
    }

    #[Scope]
    protected function forValues(Builder $query, int $first, int $second): void
    {
        $query->prewhere('value', $first)->orPrewhere('value', $second);
    }

    #[Scope]
    protected function forPositions(Builder $query, int $first, int $second): void
    {
        $query->qualify('position', $first)->orQualify('position', $second);
    }
}
