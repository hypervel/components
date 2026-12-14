<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Generator;
use Hypervel\ClickHouse\Client\Response;
use Hypervel\ClickHouse\Client\StreamContext;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\Column;
use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\ClickHouse\Query\Grammar;
use Hypervel\ClickHouse\Query\Progress;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\RawStream;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Query\ResultStream;
use Hypervel\ClickHouse\Query\Summary;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use WeakReference;

use function array_keys;
use function get_object_vars;
use function iterator_to_array;

class QueryBuilderReadTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('bufferedMethods')]
    public function testBufferedReadsRetainOptionsProcessingAndCallbackOrder(string $method): void
    {
        $builder = $this->builder()->from('events')->where('tags', ['api']);
        $table = ExternalTable::fromRows('targets', ['id' => Type::uint64()], [['id' => 1]]);
        $progress = static function (Progress $progress): void {};
        $builder->beforeQuery(function (Builder $query) use ($table, $progress): void {
            $this->assertSame(['value'], $query->columns);
            $query->settings(['max_threads' => 4])->timeout(3)->queryId('read')
                ->onProgress($progress)->externalTable($table)->retryOnConnectionLoss(false)
                ->allowStreamLikeDirectSelect()->useWritePdo();
        });
        $native = new Result(
            new Collection,
            [new Column('value', Type::int64())],
            'read',
            totals: (object) ['value' => 12],
            progress: new Progress(readRows: 3),
            summary: new Summary(readRows: 3),
            rowsBeforeLimitAtLeast: 10,
        );
        $builder->connection->expects('selectResult')->with(
            'select `value` from `events` where `tags` = ?',
            [['api']],
            false,
            Argument::satisfies(static fn (QueryOptions $options): bool => get_object_vars($options) === get_object_vars(
                QueryOptions::make()->settings(['max_threads' => 4])->timeout(3)->queryId('read')
                    ->onProgress($progress)->externalTable($table)->retryOnConnectionLoss(false)->allowStreamLikeDirectSelect(),
            )),
        )->resolves(static function () use ($native, &$nativeRows): Result {
            $rows = new Collection([(object) ['value' => 4]]);
            $nativeRows = WeakReference::create($rows);

            return $native->withRows($rows);
        });
        $builder->processor = $processor = Double::for(Processor::class)->strict();
        $processor->expects('processSelect')->resolves(function (Builder $query, array $rows): array {
            $this->assertSame(['value'], $query->columns);
            $this->assertSame(4, $rows[0]->value);

            return [(object) ['value' => 5]];
        });
        $builder->afterQuery(function (Collection $rows) use ($builder, &$nativeRows): Collection {
            $this->assertNull($nativeRows->get());
            $this->assertNull($builder->columns);
            $this->assertSame(5, $rows->first()->value);

            return new Collection([(object) ['value' => 6]]);
        });

        $result = $builder->{$method}('value');
        $rows = $result instanceof Result ? $result->rows() : $result;
        $this->assertSame(6, $rows->first()->value);
        $this->assertNull($builder->columns);
        $this->assertSame([], $builder->beforeQueryCallbacks);

        if ($result instanceof Result) {
            $this->assertSame($native->columns(), $result->columns());
            $this->assertSame($native->totals(), $result->totals());
            $this->assertSame($native->progress(), $result->progress());
            $this->assertSame($native->summary(), $result->summary());
            $this->assertSame(10, $result->rowsBeforeLimitAtLeast());
            $this->assertSame('read', $result->queryId());
        }
    }

    /**
     * Supply the buffered collection and metadata entry points.
     */
    public static function bufferedMethods(): iterable
    {
        yield 'collection' => ['get'];
        yield 'metadata' => ['result'];
    }

    #[DataProvider('bufferedMethods')]
    public function testBufferedReadsPreserveExplicitColumnsAndCleanGroupLimitKeys(string $method): void
    {
        $builder = $this->builder()->from('events')->select('value')->groupLimit(1, 'tenant_id');
        $builder->connection->expects('selectResult')->with(
            Argument::type('string'),
            [],
            true,
            QueryOptions::make(),
        )->returns(new Result(new Collection([(object) ['value' => 4, 'hypervel_row' => 1]]), [], 'read'));
        $builder->afterQuery(function (Collection $rows): void {
            $this->assertSame(['value' => 4], (array) $rows->first());
        });

        $result = $builder->{$method}('ignored');

        $this->assertSame(['value'], $builder->columns);
        $this->assertCount(1, $result instanceof Result ? $result->rows() : $result);
    }

    public function testCursorDefersCallbacksAndSupportsFilteringWithoutLosingOptionsOrCleanup(): void
    {
        $builder = $this->builder()->from('events')->where('tags', ['api']);
        $calls = 0;
        $closed = false;
        $builder->beforeQuery(function (Builder $query) use (&$calls): void {
            ++$calls;
            $query->select('value')->settings(['max_threads' => 2])->timeout(4)->queryId('cursor')->useWritePdo();
        });
        $builder->connection->expects('selectStream')->with(
            'select `value` from `events` where `tags` = ?',
            [['api']],
            false,
            QueryOptions::make()->settings(['max_threads' => 2])->timeout(4)->queryId('cursor'),
        )->returns(new ResultStream(new StreamContext(new Response('cursor')), function () use (&$closed): Generator {
            try {
                yield (object) ['value' => 1];
                yield (object) ['value' => 2];
                yield (object) ['value' => 3];
            } finally {
                $closed = true;
            }
        }));
        $builder->afterQuery(static fn (Collection $rows): Collection => $rows->first()->value === 1
            ? new Collection
            : $rows->map(static fn (stdClass $row): stdClass => (object) ['value' => $row->value * 10]));
        $cursor = $builder->cursor();

        $this->assertInstanceOf(LazyCollection::class, $cursor);
        $this->assertSame(0, $calls);
        $this->assertFalse($closed);

        foreach ($cursor as $key => $row) {
            $this->assertSame(1, $key);
            $this->assertSame(20, $row->value);
            break;
        }

        $this->assertSame(1, $calls);
        $this->assertTrue($closed);
    }

    public function testStreamCapturesSqlAndOptionsAtTheCallWithoutWrappingOrStartingTheConnectionStream(): void
    {
        $builder = $this->builder()->from('events')->where('tags', ['api']);
        $calls = 0;
        $started = false;
        $builder->beforeQuery(static function (Builder $query) use (&$calls): void {
            ++$calls;
            $query->settings(['max_threads' => 2])->queryId('snapshot');
        });
        $native = new ResultStream(new StreamContext(new Response('snapshot')), static function () use (&$started): Generator {
            $started = true;
            yield (object) ['value' => 1];
        });
        $builder->connection->expects('selectStream')->with(
            'select `value` from `events` where `tags` = ?',
            [['api']],
            true,
            QueryOptions::make()->settings(['max_threads' => 2])->queryId('snapshot'),
        )->returns($native);

        $stream = $builder->stream('value');
        $this->assertSame($native, $stream);
        $this->assertSame(1, $calls);
        $this->assertNull($builder->columns);
        $this->assertFalse($started);
        $builder->from('later')->settings(['max_threads' => 8])->queryId('later');
        $this->assertSame(1, iterator_to_array($stream)[0]->value);
        $this->assertTrue($started);
    }

    public function testStreamCapturesAfterQueryCallbacksAndKeepsTheirEmptyVersusNullBehavior(): void
    {
        $builder = $this->builder()->from('events');
        $response = new Response('rows');
        $native = new ResultStream(new StreamContext($response), static function () use ($response): Generator {
            yield (object) ['value' => 1];
            yield (object) ['value' => 2];
            yield (object) ['value' => 3];
            $response->completed = true;
        });
        $builder->connection->expects('selectStream')->returns($native);
        $builder->afterQuery(static fn (Collection $rows): Collection => match ($rows->first()->value) {
            1 => new Collection,
            2 => new Collection([null]),
            3 => $rows,
        });
        $stream = $builder->stream();
        $builder->afterQuery(static fn () => throw new RuntimeException('Added after stream capture.'));

        $this->assertNotSame($native, $stream);
        $rows = iterator_to_array($stream);
        $this->assertSame([1, 2], array_keys($rows));
        $this->assertNull($rows[1]);
        $this->assertSame(3, $rows[2]->value);
        $this->assertTrue($stream->completed());
        $this->assertSame($native->queryId(), $stream->queryId());
    }

    public function testRawStreamCapturesTheQueryWithoutRowCallbacksOrAnExtraWrapper(): void
    {
        $builder = $this->builder()->from('events')->where('id', 4)->fetchUsing(PDO::FETCH_ASSOC);
        $builder->beforeQuery(static fn (Builder $query) => $query->settings(['max_threads' => 2])->useWritePdo());
        $builder->afterQuery(static fn () => throw new RuntimeException('Raw bytes are not row collections.'));
        $started = false;
        $native = new RawStream(new StreamContext(new Response('raw')), static function () use (&$started): Generator {
            $started = true;
            yield "\x00\xff";
        });
        $builder->connection->expects('streamFormat')->with(
            'select `payload` from `events` where `id` = ?',
            'Parquet',
            [4],
            false,
            QueryOptions::make()->settings(['max_threads' => 2]),
        )->returns($native);

        $stream = $builder->streamFormat('Parquet', 'payload');
        $this->assertSame($native, $stream);
        $this->assertFalse($started);
        $this->assertNull($builder->columns);
        $this->assertSame(["\x00\xff"], iterator_to_array($stream));
        $this->assertTrue($started);
    }

    public function testStreamRejectsUnsupportedSqlAtTheCallAndRestoresTemporaryColumns(): void
    {
        $builder = $this->builder()->from('events')->whereJsonContains('payload', 'unsupported');
        $builder->connection->expects('selectStream')->never();

        try {
            $builder->stream('payload');
            $this->fail('Expected unsupported SQL to fail during capture.');
        } catch (RuntimeException $caught) {
            $this->assertStringContainsString('JSON', $caught->getMessage());
            $this->assertNull($builder->columns);
        }
    }

    #[DataProvider('bufferedMethods')]
    public function testBufferedFetchModesRejectAfterBeforeQueryCallbacks(string $method): void
    {
        $builder = $this->builder()->from('events');
        $builder->beforeQuery(static fn (Builder $query) => $query->fetchUsing(PDO::FETCH_ASSOC));
        $builder->connection->expects('selectResult')->never();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('does not support PDO fetch modes');
        $builder->{$method}();
    }

    public function testCursorDoesNotInheritATemporaryFetchOverride(): void
    {
        $builder = $this->builder()->from('events')->fetchUsing(PDO::FETCH_ASSOC);
        $cursor = $builder->cursorWithoutFetchUsing();
        $builder->connection->expects('selectStream')->never();

        $this->expectException(LogicException::class);
        $cursor->all();
    }

    public function testAggregateOverridesFetchModeWithoutChangingThePublicSetting(): void
    {
        $builder = $this->builder()->from('events')->fetchUsing(PDO::FETCH_ASSOC)->settings(['max_threads' => 2]);
        $builder->connection->expects('selectResult')->with(
            'select count(*) as `aggregate` from `events`',
            [],
            true,
            QueryOptions::make()->settings(['max_threads' => 2]),
        )->returns(new Result(new Collection([(object) ['aggregate' => 2]]), [], 'count'));

        $this->assertSame(2, $builder->count());
        $this->assertSame([PDO::FETCH_ASSOC], $builder->fetchUsing);
    }

    public function testResultRestoresColumnsAndPreservesAProcessorFailure(): void
    {
        $builder = $this->builder()->from('events');
        $builder->connection->expects('selectResult')->returns(new Result(new Collection, [], 'read'));
        $builder->processor = $processor = Double::for(Processor::class)->strict();
        $failure = new RuntimeException('Application processing failed.');
        $processor->expects('processSelect')->throws($failure);

        try {
            $builder->result('value');
            $this->fail('Expected the processor failure.');
        } catch (RuntimeException $caught) {
            $this->assertSame($failure, $caught);
            $this->assertNull($builder->columns);
        }
    }

    /**
     * Build a query with the package's concrete execution boundary.
     */
    protected function builder(): FetchScopeReadBuilder
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getDatabaseName')->returns('analytics');

        return new FetchScopeReadBuilder($connection, new Grammar($connection), new Processor);
    }
}

class FetchScopeReadBuilder extends Builder
{
    /**
     * Create a deferred cursor during a scalar helper's temporary fetch scope.
     */
    public function cursorWithoutFetchUsing(): LazyCollection
    {
        $this->fetchUsingOverride = [];

        try {
            return $this->cursor();
        } finally {
            $this->fetchUsingOverride = null;
        }
    }
}
