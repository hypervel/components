<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use DateTimeImmutable;
use Generator;
use Hypervel\ClickHouse\Client\Response;
use Hypervel\ClickHouse\Client\StreamContext;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Eloquent\Builder;
use Hypervel\ClickHouse\Eloquent\Casts\AsMap;
use Hypervel\ClickHouse\Eloquent\Model;
use Hypervel\ClickHouse\Mutations\MutationResult;
use Hypervel\ClickHouse\Mutations\MutationSync;
use Hypervel\ClickHouse\Query\Builder as QueryBuilder;
use Hypervel\ClickHouse\Query\Grammar;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\ClickHouse\Query\InsertResult;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\RawStream;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Query\ResultStream;
use Hypervel\ClickHouse\Query\Summary;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Eloquent\Attributes\Scope;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Pagination\Cursor;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Str;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use UnitEnum;

use function array_keys;
use function date_default_timezone_get;
use function date_default_timezone_set;
use function iterator_to_array;

class EloquentBuilderTest extends TestCase
{
    use VerifiesDoubles;

    public function testRichResultsRetainScopesRelationsCustomCollectionsAndMetadata(): void
    {
        $connection = $this->connection();
        $native = new Result(new Collection([(object) ['id' => 'event', 'tenant' => 'one']]), [], 'read', totals: (object) ['total' => 3]);
        $connection->expects('selectResult')->with(
            'select * from `events` where ((`tenant` = ?)) and (`active` = ?)',
            ['one', true],
            true,
            QueryOptions::make()->settings(['max_threads' => 2, 'date_time_output_format' => 'iso']),
        )->returns($native);
        $connection->expects('selectResult')->with(
            'select * from `details` where `details`.`event_id` in (?)',
            ['event'],
            true,
            Argument::any(),
        )->returns(new Result(new Collection([(object) ['id' => 'detail', 'event_id' => 'event']]), [], 'related'));
        $builder = (new ClickHouseBuilderEvent)->newQuery()->forTenant('one')->with('details')
            ->withGlobalScope('active', static fn (Builder $query) => $query->where('active', true))
            ->settings(['max_threads' => 2]);
        $builder->afterQuery(function (Collection $rows): void {
            $this->assertInstanceOf(ClickHouseEventCollection::class, $rows);
            $this->assertTrue($rows->first()->relationLoaded('details'));
            $this->assertSame('detail', $rows->first()->details->first()->id);
        });

        $result = $builder->result();

        $this->assertInstanceOf(ClickHouseEventCollection::class, $result->rows());
        $this->assertInstanceOf(ClickHouseBuilderEvent::class, $result->rows()->first());
        $this->assertSame('analytics', $result->rows()->first()->getConnectionName());
        $this->assertSame($native->totals(), $result->totals());
        $this->assertSame($native->summary(), $result->summary());
        $this->assertSame($native->columns(), $result->columns());
        $this->assertSame('read', $result->queryId());
        $this->assertSame(['one'], $builder->getQuery()->getBindings());
    }

    public function testEmptyRichResultsStillRunCallbacksWithoutLoadingRelations(): void
    {
        $connection = $this->connection();
        $connection->expects('selectResult')->returns(new Result(new Collection, [], 'empty'));
        $replacement = new Collection(['empty']);
        $builder = (new ClickHouseBuilderEvent)->newQuery()->with('details');
        $builder->afterQuery(function (Collection $rows) use ($replacement): Collection {
            $this->assertInstanceOf(ClickHouseEventCollection::class, $rows);
            $this->assertTrue($rows->isEmpty());

            return $replacement;
        });

        $this->assertSame($replacement, $builder->result()->rows());
    }

    public function testStreamsCaptureTheQueryHydrateLazilyAndKeepCallbackAndCleanupSemantics(): void
    {
        $connection = $this->connection();
        $started = false;
        $closed = false;
        $response = new Response('stream');
        $native = new ResultStream(new StreamContext($response), static function () use (&$started, &$closed): Generator {
            $started = true;

            try {
                yield (object) ['id' => 'dropped'];
                yield (object) ['id' => 'kept'];
                yield (object) ['id' => 'unconsumed'];
            } finally {
                $closed = true;
            }
        });
        $connection->expects('selectResult')->never();
        $connection->expects('selectStream')->with(
            'select `id` from `events` where (`tenant` = ?)',
            ['one'],
            true,
            QueryOptions::make()->queryId('stream')->settings(['date_time_output_format' => 'iso']),
        )->returns($native);
        $builder = (new ClickHouseBuilderEvent)->newQuery()->forTenant('one')->with('details')->queryId('stream');
        $builder->afterQuery(function (Collection $rows): Collection {
            $this->assertInstanceOf(ClickHouseEventCollection::class, $rows);
            $this->assertInstanceOf(ClickHouseBuilderEvent::class, $rows->first());
            $this->assertFalse($rows->first()->relationLoaded('details'));

            return $rows->first()->id === 'dropped' ? new Collection([null]) : $rows;
        });
        $stream = $builder->stream('id');
        $this->assertFalse($started);
        $builder->from('later')->queryId('later');
        $builder->afterQuery(static fn () => throw new RuntimeException('Registered after stream capture.'));

        foreach ($stream as $model) {
            $this->assertSame('kept', $model->id);
            $this->assertSame('events', $model->getTable());
            $this->assertSame('analytics', $model->getConnectionName());
            break;
        }

        $this->assertTrue($started);
        $this->assertTrue($closed);
        $this->assertFalse($stream->completed());
        $this->assertSame('stream', $stream->queryId());
    }

    public function testStreamHydrationWithoutCallbacksRetainsCompletionMetadata(): void
    {
        $connection = $this->connection();
        $response = new Response('complete');
        $response->totals = (object) ['total' => 1];
        $native = new ResultStream(new StreamContext($response), static function () use ($response): Generator {
            yield (object) ['id' => 'event'];
            $response->completed = true;
        });
        $connection->expects('selectStream')->returns($native);
        $stream = (new ClickHouseBuilderEvent)->newQuery()->stream();

        $this->assertInstanceOf(ClickHouseBuilderEvent::class, iterator_to_array($stream)[0]);
        $this->assertTrue($stream->completed());
        $this->assertSame($response->totals, $stream->totals());
    }

    public function testRawExportsNeverHydrateOrCallRowCallbacks(): void
    {
        $connection = $this->connection();
        $native = new RawStream(new StreamContext(new Response('raw')), static function (): Generator {
            yield "\0\xff";
        });
        $connection->expects('streamFormat')->with(
            'select * from `events` where (`tenant` = ?)',
            'Parquet',
            ['one'],
            true,
            Argument::any(),
        )->returns($native);
        $builder = (new ClickHouseBuilderEvent)->newQuery()->forTenant('one')->with('details');
        $builder->afterQuery(static fn () => throw new RuntimeException('Raw exports bypass row callbacks.'));

        $this->assertSame($native, $builder->streamFormat('Parquet'));
        $this->assertSame(["\0\xff"], iterator_to_array($native));
    }

    public function testCastAwareBulkInsertionKeepsDefaultsIdsTimestampsAndInsertDestination(): void
    {
        $connection = $this->connection();
        Date::setTestNow('2026-09-09 12:00:00.123456');
        $connection->expects('insertBatch')->resolves(function (string $sql, array $columns, array $rows): bool {
            $this->assertSame('insert into `events_ingest` (`counter`, `created_at`, `day`, `id`, `labels`, `updated_at`) format JSONEachRow', $sql);
            $this->assertCount(2, $rows);

            foreach ($rows as $row) {
                $this->assertSame($columns, array_keys($row));
                $this->assertSame('7', $row['counter']);
                $this->assertSame('2026-09-10', $row['day']);
                $this->assertTrue(Str::isUuid($row['id']));
                $this->assertSame('2026-09-09T12:00:00.123456+00:00', $row['created_at']);
                $this->assertSame($row['created_at'], $row['updated_at']);
                $this->assertInstanceOf(MapValue::class, $row['labels']);
                $this->assertSame('eu', $row['labels']['region']);
            }

            $this->assertNotSame($rows[0]['id'], $rows[1]['id']);

            return true;
        });
        $model = (new ClickHouseBulkEvent)->setInsertTable('events_ingest');
        $builder = $model->newQuery();
        $row = ['labels' => ['region' => 'eu'], 'day' => new DateTimeImmutable('2026-09-10T01:00:00+09:00')];

        $this->assertTrue($builder->fillAndInsert([$row, $row]));
        $this->assertSame('events', $builder->getQuery()->from);
        $this->assertSame(['counter' => '7'], $model->getAttributes());
    }

    #[DataProvider('insertTerminals')]
    public function testInsertTerminalsReturnNativeResultsAndKeepTheCapturedDestination(string $method): void
    {
        $connection = $this->connection();
        $model = (new ClickHouseBuilderEvent)->setInsertTable('events_ingest');
        $builder = $model->newQuery()->settings(['max_threads' => 2])->queryId('insert')->compressUploads(false);
        $model->setInsertTable('changed_after_attachment');
        $rows = [['id' => 'event', 'tags' => ['api']]];
        $columns = ['id', 'tags'];
        $options = InsertOptions::make();
        $queryOptions = QueryOptions::make()->settings(['max_threads' => 2])->queryId('insert')->compressUploads(false);
        $insert = new InsertResult('insert', new Summary(writtenRows: 1), true);
        $sql = 'insert into `events_ingest` (`id`, `tags`) format JSONEachRow';

        if ($method === 'insert') {
            $connection->expects('insertBatch')->with($sql, $columns, $rows, $queryOptions)->returns(true);
            $this->assertTrue($builder->insert($rows));
        } elseif ($method === 'insertUsing') {
            $connection->expects('insertResult')->with(
                'insert into `events_ingest` (`id`, `tags`) select ?, ?',
                ['event', ['api']],
                $queryOptions,
                InsertOptions::make()->synchronous(),
            )->returns(new Result(new Collection, [], 'insert', summary: new Summary(writtenRows: 1)));
            $this->assertSame(1, $builder->insertUsing($columns, static fn (QueryBuilder $query) => $query->selectRaw('?, ?', ['event', ['api']])));
        } elseif ($method === 'insertFormat') {
            $source = ["event\t['api']\n"];
            $connection->expects('insertFormat')->with(
                'insert into `events_ingest` (`id`, `tags`) format TSV',
                $source,
                'TSV',
                Argument::same($options),
                $queryOptions,
            )->returns($insert);
            $this->assertSame($insert, $builder->insertFormat($source, 'TSV', $columns, $options));
        } else {
            $source = static function () use ($rows): Generator {
                yield from $rows;
            };
            $expected = $method === 'insertRows' ? $insert : 'insert';
            $connection->expects($method)->with($sql, Argument::same($source), $columns, Argument::same($options), $queryOptions)->returns($expected);
            $this->assertSame($expected, $builder->{$method}($source, $columns, $options));
        }

        $this->assertSame('events', $builder->getQuery()->from);
        $this->assertSame('events', $model->getTable());
        $this->assertSame($queryOptions->settings, $builder->getQuery()->getQueryOptions()->settings);
    }

    public static function insertTerminals(): iterable
    {
        yield ['insert'];
        yield ['insertRows'];
        yield ['insertRowsWithoutWaiting'];
        yield ['insertFormat'];
        yield ['insertUsing'];
    }

    public function testFillAndInsertGetIdReturnsTheAssignedKeyFromAnInsertIntoTheWriteTable(): void
    {
        $connection = $this->connection();
        $connection->expects('insertBatch')->with(
            'insert into `events_ingest` (`id`) format JSONEachRow',
            ['id'],
            [['id' => 'event']],
            Argument::any(),
        )->returns(true);
        $builder = (new ClickHouseBuilderEvent)->setInsertTable('events_ingest')->newQuery();

        $this->assertSame('event', $builder->fillAndInsertGetId(['id' => 'event']));
    }

    public function testUnconfiguredInsertDestinationHonorsFromAndLeavesRawValuesUncast(): void
    {
        $connection = $this->connection();
        $date = new DateTimeImmutable('2026-09-09T01:00:00+09:00');
        $rows = [['day' => $date, 'labels' => ['region' => 'eu']]];
        $connection->expects('insertBatch')->with(
            'insert into `manual` (`day`, `labels`) format JSONEachRow',
            ['day', 'labels'],
            Argument::satisfies(fn (array $actual): bool => $actual === $rows),
            Argument::any(),
        )->returns(true);
        $builder = (new ClickHouseBuilderEvent)->mergeCasts(['day' => 'date', 'labels' => AsMap::class])->newQuery()->from('manual');

        $this->assertTrue($builder->insert($rows));
        $this->assertSame('manual', $builder->getQuery()->from);
    }

    public function testStreamCallbackFailurePreservesIdentityAndClosesItsSource(): void
    {
        $connection = $this->connection();
        $closed = false;
        $source = new ResultStream(new StreamContext(new Response('failure')), static function () use (&$closed): Generator {
            try {
                yield (object) ['id' => 'event'];
            } finally {
                $closed = true;
            }
        });
        $connection->expects('selectStream')->returns($source);
        $failure = new RuntimeException('Application callback failed.');
        $builder = (new ClickHouseBuilderEvent)->newQuery()->afterQuery(static fn () => throw $failure);
        $stream = $builder->stream();

        try {
            iterator_to_array($stream);
            $this->fail('The callback failure must propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertTrue($closed);
        $this->assertFalse($stream->completed());
    }

    #[DataProvider('unsupportedPersistence')]
    public function testUniquenessDependentHelpersRejectBeforeReadingOrWriting(string $method, array $arguments): void
    {
        $connection = $this->connection();
        $connection->expects('selectResult')->never();
        $connection->expects('insertBatch')->never();
        $builder = (new ClickHouseBuilderEvent)->newQuery();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ClickHouse');

        $builder->{$method}(...$arguments);
    }

    public static function unsupportedPersistence(): iterable
    {
        yield ['firstOrCreate', [['id' => 'event']]];
        yield ['createOrFirst', [['id' => 'event']]];
        yield ['updateOrCreate', [['id' => 'event'], ['name' => 'event']]];
        yield ['incrementOrCreate', [['id' => 'event']]];
        yield ['updateOrInsert', [['id' => 'event'], ['name' => 'event']]];
        yield ['upsert', [[['id' => 'event']], ['id']]];
        yield ['fillAndInsertGetId', [['name' => 'event']]];
        yield ['fillAndInsertOrIgnore', [[['id' => 'event']]]];
        yield ['insertOrIgnoreReturning', [[['id' => 'event']]]];
        yield ['insertReturning', [[['id' => 'event']]]];
    }

    public function testFirstOrNewRetainsItsNonPersistentContract(): void
    {
        $connection = $this->connection();
        $connection->expects('selectResult')->returns(new Result(new Collection, [], 'missing'));
        $connection->expects('insertBatch')->never();

        $model = (new ClickHouseBuilderEvent)->newQuery()->firstOrNew(['id' => 'event'], ['tenant' => 'one']);

        $this->assertFalse($model->exists);
        $this->assertSame('event', $model->id);
        $this->assertSame('one', $model->tenant);
    }

    public function testModelReadsRequestIsoDateTimesWithoutBreakingEmbeddedSubqueriesOrCallerOverrides(): void
    {
        $connection = $this->connection();
        $iso = QueryOptions::make()->settings(['date_time_output_format' => 'iso']);

        $connection->expects('selectResult')->with(
            'select * from `events` where exists (select * from `details` where `events`.`id` = `details`.`event_id`) and `id` in (select `event_id` from `details`)',
            [],
            true,
            $iso,
        )->returns(new Result(new Collection, [], 'embedded'));
        (new ClickHouseBuilderEvent)->newQuery()
            ->whereHas('details')
            ->whereIn('id', (new ClickHouseBuilderDetail)->newQuery()->select('event_id'))
            ->get();

        $connection->expects('selectResult')->with(
            'select `occurred_at` from `events`',
            [],
            true,
            $iso,
        )->returns(new Result(new Collection([(object) ['occurred_at' => '2026-09-08T16:02:03.123456Z']]), [], 'pluck'));
        $plucked = (new ClickHouseBuilderEvent)->mergeCasts(['occurred_at' => 'immutable_datetime'])->newQuery()->pluck('occurred_at');
        $this->assertSame('2026-09-08T16:02:03.123456+00:00', $plucked->first()->format('Y-m-d\TH:i:s.uP'));

        $connection->expects('selectResult')->with(
            'select * from `events` where `id` = ?',
            ['event'],
            true,
            $iso,
        )->returns(new Result(new Collection([(object) ['id' => 'event']]), [], 'raw'));
        $models = (new ClickHouseBuilderEvent)->newQuery()->fromQuery('select * from `events` where `id` = ?', ['event']);
        $this->assertSame(['event'], $models->pluck('id')->all());

        $connection->expects('selectResult')->with(
            'select max(`occurred_at`) as `aggregate` from (select * from `events` limit 1 by `tenant`) as `aggregate_table`',
            [],
            true,
            $iso,
        )->returns(new Result(new Collection([(object) ['aggregate' => '2026-09-08T16:02:03.123456Z']]), [], 'aggregate'));
        $this->assertSame('2026-09-08T16:02:03.123456Z', (new ClickHouseBuilderEvent)->newQuery()->limitBy(1, 'tenant')->max('occurred_at'));

        $connection->expects('selectResult')->with(
            'select * from `events`',
            [],
            true,
            QueryOptions::make()->settings(['date_time_output_format' => 'basic']),
        )->returns(new Result(new Collection, [], 'override'));
        (new ClickHouseBuilderEvent)->newQuery()->settings(['date_time_output_format' => 'basic'])->get();
    }

    #[TestWith(['whereHas'])]
    #[TestWith(['withExists'])]
    public function testRelationshipSubqueriesRejectSettingsAddedBeforeCompilation(string $method): void
    {
        $this->connection();
        $builder = (new ClickHouseBuilderEvent)->newQuery();
        $constraint = fn (Builder $query) => $query->beforeQuery(fn (QueryBuilder $query) => $query->settings(['max_threads' => 2]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Request options belong to the outer statement');

        if ($method === 'whereHas') {
            $builder->whereHas('details', $constraint, '>=', 2);
        } else {
            $builder->withExists(['details' => $constraint]);
        }
    }

    public function testScopesIsolatePrewhereAndQualifyOrConditionsWithinNestedGroups(): void
    {
        $this->connection();
        $builder = (new ClickHouseBuilderEvent)->newQuery()
            ->prewhere('tenant', 'one')
            ->withGlobalScope('tenant_prewhere', static fn (Builder $query) => $query->prewhere('status', 'open')->orPrewhere('status', 'pending'))
            ->withGlobalScope('rank_qualify', static fn (Builder $query) => $query->qualify('rank', 1)->orQualify('rank', 2))
            ->qualify('bucket', 'primary')
            ->forAlternatePrewhereAndQualify();

        $sql = $builder->toBase()->toSql();
        $this->assertSame(
            'select * from `events` prewhere ((`tenant` = ?) and (`kind` = ? or `kind` = ?)) and (`status` = ? or `status` = ?)'
            . ' qualify ((`bucket` = ?) and (`score` = ? or `score` = ?)) and (`rank` = ? or `rank` = ?)',
            $sql,
        );
        $this->assertSame(['one', 'a', 'b', 'open', 'pending', 'primary', 10, 20, 1, 2], $builder->toBase()->getBindings());
    }

    public function testStreamAppliesGlobalPreventLazyLoadingWithoutClearingModelOptIn(): void
    {
        $connection = $this->connection();
        $connection->expects('selectStream')->returns(new ResultStream(
            new StreamContext(new Response('lazy')),
            static function (): Generator {
                yield (object) ['id' => 'event'];
            },
        ));
        Model::preventLazyLoading();

        try {
            $models = iterator_to_array((new ClickHouseBuilderEvent)->newQuery()->stream());
            $this->assertTrue($models[0]->preventsLazyLoading);
        } finally {
            Model::preventLazyLoading(false);
        }
    }

    public function testUpdateMutationAppliesGlobalScopesOnce(): void
    {
        $connection = $this->connection();
        $connection->allows('pretending')->returns(false);
        $calls = 0;
        $connection->expects('statementResult')->with(
            'alter table `events` update `status` = ? where (`tenant` = ?)',
            ['closed', 'one'],
            Argument::any(),
        )->returns(new Result(new Collection, [], 'mutation'));
        $builder = (new ClickHouseBuilderEvent)->newQuery()->withGlobalScope('tenant', static function (Builder $query) use (&$calls): void {
            ++$calls;
            $query->where('tenant', 'one');
        });

        $result = $builder->updateMutation(['status' => 'closed'], MutationSync::Async);

        $this->assertInstanceOf(MutationResult::class, $result);
        $this->assertSame(1, $calls);
    }

    public function testCursorPaginationPreservesDateTimeOffsetMicrosecondsAndDateCastBindings(): void
    {
        $connection = $this->connection();
        $iso = QueryOptions::make()->settings(['date_time_output_format' => 'iso']);
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Australia/Sydney');

        try {
            $connection->expects('selectResult')->with(
                'select * from `events` order by `occurred_at` asc, `id` asc limit 2',
                [],
                true,
                $iso,
            )->returns(new Result(new Collection([
                (object) ['id' => 'a', 'occurred_at' => '2026-09-08T16:02:03.123456Z'],
                (object) ['id' => 'b', 'occurred_at' => '2026-09-08T16:02:03.654321Z'],
            ]), [], 'datetime-page-1'));

            $model = (new ClickHouseBuilderEvent)->mergeCasts([
                'occurred_at' => 'immutable_datetime',
                'day' => 'date',
            ]);
            $first = $model->newQuery()->orderBy('occurred_at')->orderBy('id')->cursorPaginate(1);
            $nextCursor = $first->nextCursor();

            $this->assertInstanceOf(Cursor::class, $nextCursor);
            $this->assertSame('2026-09-09T02:02:03.123456+10:00', $nextCursor->parameter('occurred_at'));

            $connection->expects('selectResult')->with(
                'select * from `events` where (`occurred_at` > ? or (`occurred_at` = ? and (`id` > ?))) order by `occurred_at` asc, `id` asc limit 2',
                ['2026-09-08T16:02:03.123456+00:00', '2026-09-08T16:02:03.123456+00:00', 'a'],
                true,
                $iso,
            )->returns(new Result(new Collection([
                (object) ['id' => 'b', 'occurred_at' => '2026-09-08T16:02:03.654321Z'],
            ]), [], 'datetime-page-2'));

            $second = $model->newQuery()->orderBy('occurred_at')->orderBy('id')->cursorPaginate(1, cursor: $nextCursor);
            $this->assertSame(['b'], $second->getCollection()->modelKeys());

            $connection->expects('selectResult')->with(
                'select * from `events` order by `day` asc, `id` asc limit 2',
                [],
                true,
                $iso,
            )->returns(new Result(new Collection([
                (object) ['id' => 'a', 'day' => '2026-09-09'],
                (object) ['id' => 'b', 'day' => '2026-09-10'],
            ]), [], 'date-page-1'));

            $dayFirst = $model->newQuery()->orderBy('day')->orderBy('id')->cursorPaginate(1);
            $dayCursor = $dayFirst->nextCursor();
            $this->assertInstanceOf(Cursor::class, $dayCursor);

            $connection->expects('selectResult')->with(
                'select * from `events` where (`day` > ? or (`day` = ? and (`id` > ?))) order by `day` asc, `id` asc limit 2',
                ['2026-09-09', '2026-09-09', 'a'],
                true,
                $iso,
            )->returns(new Result(new Collection([
                (object) ['id' => 'b', 'day' => '2026-09-10'],
            ]), [], 'date-page-2'));

            $daySecond = $model->newQuery()->orderBy('day')->orderBy('id')->cursorPaginate(1, cursor: $dayCursor);
            $this->assertSame(['b'], $daySecond->getCollection()->modelKeys());
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    protected function connection(): Connection
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getDatabaseName')->returns('analytics');
        $connection->allows('getName')->returns('analytics');
        $connection->allows('getNameWithReadWriteType')->returns('analytics');
        $connection->allows('getWritableName')->returns('analytics');
        $grammar = new Grammar($connection);
        $connection->allows('getQueryGrammar')->returns($grammar);
        $connection->allows('query')->resolves(fn () => new QueryBuilder($connection, $grammar, new Processor));
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->allows('connection')->returns($connection);
        Model::setConnectionResolver($resolver);

        return $connection;
    }
}

class ClickHouseBuilderEvent extends Model
{
    public bool $timestamps = false;

    protected UnitEnum|string|null $connection = 'analytics';

    protected ?string $table = 'events';

    protected array $guarded = [];

    #[Scope]
    protected function forTenant(Builder $query, string $tenant): void
    {
        $query->where('tenant', $tenant);
    }

    #[Scope]
    protected function forAlternatePrewhereAndQualify(Builder $query): void
    {
        $query->prewhere('kind', 'a')->orPrewhere('kind', 'b')
            ->qualify('score', 10)->orQualify('score', 20);
    }

    public function details(): HasMany
    {
        return $this->hasMany(ClickHouseBuilderDetail::class, 'event_id');
    }

    public function newCollection(array $models = []): EloquentCollection
    {
        return new ClickHouseEventCollection($models);
    }
}

class ClickHouseBuilderDetail extends ClickHouseBuilderEvent
{
    protected ?string $table = 'details';
}

class ClickHouseEventCollection extends EloquentCollection
{
}

class ClickHouseBulkEvent extends ClickHouseBuilderEvent
{
    use HasUuids;

    public bool $timestamps = true;

    protected array $attributes = ['counter' => '7'];

    protected array $casts = ['counter' => 'integer', 'day' => 'date', 'labels' => AsMap::class];
}
