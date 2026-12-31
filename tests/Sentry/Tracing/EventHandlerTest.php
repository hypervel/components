<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Tracing;

use Error;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Events\TransactionBeginning;
use Hypervel\Database\Events\TransactionCommitted;
use Hypervel\Database\Events\TransactionRolledBack;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Events\Dispatcher;
use Hypervel\Http\Request;
use Hypervel\Routing\Events\PreparingResponse;
use Hypervel\Routing\Events\ResponsePrepared;
use Hypervel\Sentry\Tracing\EventHandler;
use Hypervel\Support\Redactor;
use Hypervel\Tests\Sentry\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use RuntimeException;
use Sentry\SentrySdk;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanStatus;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function method_exists;

class EventHandlerTest extends TestCase
{
    use VerifiesDoubles;

    protected array $defaultSetupConfig = [
        'sentry.traces_sample_rate' => 1.0,
    ];

    public function testMissingEventHandlerThrowsException(): void
    {
        $this->expectException(RuntimeException::class);

        $handler = new EventHandler(config()->array('sentry.tracing'), $this->app->make(Redactor::class));

        /* @noinspection PhpUndefinedMethodInspection */
        $handler->thisIsNotAHandlerAndShouldThrowAnException();
    }

    public function testAllMappedEventHandlersExist(): void
    {
        $this->tryAllEventHandlerMethods(
            $this->getEventHandlerMapFromEventHandler()
        );
    }

    public function testTransactionsAndQueriesAreOwnedByTheirExactConnection(): void
    {
        $handler = new EventHandler(config()->array('sentry.tracing'), $this->app->make(Redactor::class));
        $transaction = $this->startTransaction();
        $firstConnection = $this->connection('first');
        $secondConnection = $this->connection('second');

        $handler->transactionBeginning(new TransactionBeginning($firstConnection));
        $first = $this->lastRecordedSpan($transaction);
        $handler->transactionBeginning(new TransactionBeginning($secondConnection));
        $second = $this->lastRecordedSpan($transaction);
        $handler->queryExecuted(new QueryExecuted('select first', [], 2.0, $firstConnection));
        $firstQuery = $this->lastRecordedSpan($transaction);
        $handler->transactionBeginning(new TransactionBeginning($firstConnection));
        $nestedFirst = $this->lastRecordedSpan($transaction);
        $handler->queryExecuted(new QueryExecuted('select nested', [], 2.0, $firstConnection));
        $nestedQuery = $this->lastRecordedSpan($transaction);
        $handler->transactionCommitted(new TransactionCommitted($firstConnection));
        $handler->queryExecuted(new QueryExecuted('select outer', [], 2.0, $firstConnection));
        $outerQuery = $this->lastRecordedSpan($transaction);
        $handler->transactionRolledBack(new TransactionRolledBack($secondConnection));
        $handler->transactionCommitted(new TransactionCommitted($firstConnection));

        $this->assertEquals($transaction->getSpanId(), $first->getParentSpanId());
        $this->assertEquals($transaction->getSpanId(), $second->getParentSpanId());
        $this->assertEquals($first->getSpanId(), $firstQuery->getParentSpanId());
        $this->assertEquals($first->getSpanId(), $nestedFirst->getParentSpanId());
        $this->assertEquals($nestedFirst->getSpanId(), $nestedQuery->getParentSpanId());
        $this->assertEquals($first->getSpanId(), $outerQuery->getParentSpanId());
        $this->assertSame(SpanStatus::ok(), $nestedFirst->getStatus());
        $this->assertSame(SpanStatus::ok(), $first->getStatus());
        $this->assertSame(SpanStatus::internalError(), $second->getStatus());
        $this->assertSame($transaction, SentrySdk::getCurrentHub()->getSpan());
        $handler->queryExecuted(new QueryExecuted('select outside', [], 2.0, $firstConnection));
        $this->assertEquals($transaction->getSpanId(), $this->lastRecordedSpan($transaction)->getParentSpanId());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPartialRollbackAndAfterCommitQueriesKeepTheirOriginalParents(bool $deferred): void
    {
        $transaction = $this->startTransaction();
        $connection = $this->connection('partial');
        $events = $this->app->make('events');
        $connection->setEventDispatcher($events);
        $connection->setTransactionManager(new DatabaseTransactionsManager);
        $work = static function () use ($connection): void {
            $connection->beginTransaction();
            $connection->beginTransaction();
            $connection->beginTransaction();
            $connection->rollBack(1);
            $connection->select('select 1');
            $connection->afterCommit(static fn () => $connection->select('select 2'));
            $connection->commit();
        };

        $deferred ? $events->defer($work) : $work();

        [, $outer, $first, $second, $inside, $outside] = $transaction->getSpanRecorder()->getSpans();
        $this->assertSame(SpanStatus::internalError(), $first->getStatus());
        $this->assertSame(SpanStatus::internalError(), $second->getStatus());
        $this->assertSame(SpanStatus::ok(), $outer->getStatus());
        $this->assertEquals($outer->getSpanId(), $inside->getParentSpanId());
        $this->assertEquals($transaction->getSpanId(), $outside->getParentSpanId());
    }

    #[TestWith([0])]
    #[TestWith([1])]
    public function testRollbackLeavesTheReplacementStartedInItsCallbackOpen(int $level): void
    {
        $transaction = $this->startTransaction();
        $connection = $this->connection('replacement');
        $connection->setEventDispatcher($this->app->make('events'));
        $connection->setTransactionManager(new DatabaseTransactionsManager);
        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->afterRollBack(static fn () => $connection->beginTransaction());
        $connection->rollBack($level);
        $connection->select('select 1');

        [, $outer, $inner, $replacement, $query] = $transaction->getSpanRecorder()->getSpans();
        $this->assertSame(SpanStatus::internalError(), $inner->getStatus());
        $this->assertNull($replacement->getEndTimestamp());
        $this->assertEquals(($level === 0 ? $transaction : $outer)->getSpanId(), $replacement->getParentSpanId());
        $this->assertEquals($replacement->getSpanId(), $query->getParentSpanId());

        $connection->commit();
        $connection->rollBack(0);
        $this->assertSame(SpanStatus::ok(), $replacement->getStatus());
        $this->assertSame(SpanStatus::internalError(), $outer->getStatus());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testSavepointTracedWithoutItsOuterBeginSurvivesAReplacementTransaction(bool $sampled): void
    {
        $connection = $this->connection('partial-trace');
        $connection->setEventDispatcher($this->app->make('events'));
        $connection->setTransactionManager(new DatabaseTransactionsManager);
        $connection->beginTransaction();
        $transaction = $this->startTransaction();
        $connection->beginTransaction();
        $savepoint = $this->lastRecordedSpan($transaction);

        $connection->afterRollBack(function () use ($connection, $transaction, $savepoint, $sampled): void {
            $hub = SentrySdk::getCurrentHub();
            $hub->setSpan($sampled ? $transaction : null);
            $connection->beginTransaction();
            $connection->beginTransaction();
            $connection->select('select 1');
            $connection->rollBack(1);
            $connection->commit();
            $hub->setSpan($transaction);

            $this->assertNull($savepoint->getEndTimestamp());

            if (! $sampled) {
                $this->assertSame($savepoint, $this->lastRecordedSpan($transaction));
            }
        });

        $connection->rollBack(0);
        $this->assertSame(SpanStatus::internalError(), $savepoint->getStatus());
    }

    public function testNestedPreparedResponseDoesNotFinishTheOuterResponse(): void
    {
        $this->startTransaction();
        $hub = SentrySdk::getCurrentHub();
        $request = Request::create('/nested');
        $this->dispatchHypervelEvent(new PreparingResponse($request, 'payload'));
        $span = $hub->getSpan();

        $this->app->make('router')->prepareResponse($request, new Response);
        $this->assertNull($span->getEndTimestamp());
        $this->assertSame($span, $hub->getSpan());

        $this->dispatchHypervelEvent(new ResponsePrepared($request, new Response));
        $this->assertNotNull($span->getEndTimestamp());
    }

    public function testResponseAndTransactionSpansUseIndependentOwnership(): void
    {
        $handler = new EventHandler(config()->array('sentry.tracing'), $this->app->make(Redactor::class));
        $transaction = $this->startTransaction();
        $request = Request::create('/response');
        $connection = $this->connection('response');

        $handler->responsePreparing(new PreparingResponse($request, 'payload'));
        $responseSpan = SentrySdk::getCurrentHub()->getSpan();
        $handler->transactionBeginning(new TransactionBeginning($connection));
        $databaseSpan = $this->lastRecordedSpan($transaction);

        $this->assertSame($responseSpan, SentrySdk::getCurrentHub()->getSpan());
        $this->assertEquals($responseSpan->getSpanId(), $databaseSpan->getParentSpanId());

        $handler->responsePrepared(new ResponsePrepared($request, new Response));

        $this->assertSame($transaction, SentrySdk::getCurrentHub()->getSpan());
        $this->assertNotNull($responseSpan->getEndTimestamp());
        $this->assertNull($databaseSpan->getEndTimestamp());

        $handler->transactionCommitted(new TransactionCommitted($connection));

        $this->assertSame(SpanStatus::ok(), $databaseSpan->getStatus());
    }

    public function testNullQueryTimeCreatesAnInstantaneousSpanWithoutOriginResolution(): void
    {
        $tracingConfig = config()->array('sentry.tracing');
        $tracingConfig['sql_origin'] = true;
        $tracingConfig['sql_origin_threshold_ms'] = 0;
        $handler = new EventHandler($tracingConfig, $this->app->make(Redactor::class));
        $transaction = $this->startTransaction();

        $handler->queryExecuted(new QueryExecuted(
            'select without timing',
            [],
            null,
            $this->connection('untimed'),
        ));

        $span = $this->lastRecordedSpan($transaction);
        $this->assertSame($span->getStartTimestamp(), $span->getEndTimestamp());
        $this->assertArrayNotHasKey('code.filepath', $span->getData());
    }

    public function testThrowableFromInstrumentationDoesNotReachApplicationCode(): void
    {
        $this->startTransaction();
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getName')->returns('throwing');
        $connection->expects('getDatabaseName')->throws(new Error('broken instrumentation'));
        $handler = new EventHandler(config()->array('sentry.tracing'), $this->app->make(Redactor::class));

        $handler->queryExecuted(new QueryExecuted('select 1', [], 1.0, $connection));
    }

    public function testPretendedQueriesDoNotRecordDatabaseSpans(): void
    {
        $events = new Dispatcher;
        $handler = new EventHandler(config()->array('sentry.tracing'), $this->app->make(Redactor::class));
        $handler->subscribe($events);

        $transaction = $this->startTransaction();
        $connection = $this->connection('pretend');
        $connection->setEventDispatcher($events);

        $events->defer(static function () use ($connection): void {
            $connection->pretend(static function (Connection $connection): void {
                $connection->statement('drop table "users"');

                $connection->withoutPretending(static function () use ($connection): void {
                    $connection->select('select 1');
                });
            });
        });

        $recorded = array_values(array_filter(
            $transaction->getSpanRecorder()->getSpans(),
            static fn (Span $span): bool => $span->getOp() === 'db.sql.query',
        ));

        $this->assertCount(1, $recorded);
        $this->assertSame('select 1', $recorded[0]->getDescription());
    }

    #[TestWith([false], 'direct cancellation')]
    #[TestWith([true], 'wrapped cancellation')]
    public function testCancellationFromInstrumentationReachesApplicationCode(bool $wrapped): void
    {
        $this->startTransaction();
        $cancellation = new CanceledException('Request canceled');

        if ($wrapped) {
            $cancellation = new RuntimeException('Instrumentation cleanup failed.', previous: $cancellation);
        }

        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getName')->returns('canceled');
        $connection->expects('getDatabaseName')->throws($cancellation);
        $handler = new EventHandler(config()->array('sentry.tracing'), $this->app->make(Redactor::class));

        $caught = null;

        try {
            $handler->queryExecuted(new QueryExecuted('select 1', [], 1.0, $connection));
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($cancellation, $caught);
    }

    public function testCoroutineExitFinishesOnlyAbandonedResponseAndTransactionSpans(): void
    {
        $this->startTransaction();
        $result = new Channel(1);
        $observedRestoredSpan = null;

        $coroutineId = Coroutine::create(function () use (&$observedRestoredSpan, $result): void {
            $hub = SentrySdk::getCurrentHub();
            $root = $hub->getSpan();
            Coroutine::defer(static function () use (&$observedRestoredSpan): void {
                $observedRestoredSpan = SentrySdk::getCurrentHub()->getSpan();
            });
            $handler = new EventHandler(config()->array('sentry.tracing'), $this->app->make(Redactor::class));
            $connection = $this->connection('abandoned');
            $handler->responsePreparing(new PreparingResponse(Request::create('/abandoned'), 'payload'));
            $responseSpan = $hub->getSpan();
            $handler->transactionBeginning(new TransactionBeginning($connection));
            $transactionSpan = $this->lastRecordedSpan($root);
            $result->push([$root, $responseSpan, $transactionSpan]);
        });

        [$root, $responseSpan, $transactionSpan] = $result->pop(1.0);
        Coroutine::join([$coroutineId], 1.0);

        $this->assertSame($root, $observedRestoredSpan);
        $this->assertSame(SpanStatus::internalError(), $responseSpan->getStatus());
        $this->assertSame(SpanStatus::internalError(), $transactionSpan->getStatus());
        $this->assertNotNull($responseSpan->getEndTimestamp());
        $this->assertNotNull($transactionSpan->getEndTimestamp());
    }

    /**
     * Assert that a handler method exists for each mapped event.
     */
    private function tryAllEventHandlerMethods(array $methods): void
    {
        $handler = new EventHandler(config()->array('sentry.tracing'), $this->app->make(Redactor::class));

        $methods = array_map(static function (string $method): string {
            return "{$method}Handler";
        }, array_unique(array_values($methods)));

        foreach ($methods as $handlerMethod) {
            $this->assertTrue(method_exists($handler, $handlerMethod));
        }
    }

    /**
     * Get the event handler map from the event handler.
     */
    private function getEventHandlerMapFromEventHandler(): array
    {
        $class = new ReflectionClass(EventHandler::class);

        $attributes = $class->getStaticProperties();

        return $attributes['eventHandlerMap'];
    }

    /**
     * Create an in-memory SQLite connection with the given name.
     */
    private function connection(string $name): Connection
    {
        return new SQLiteConnection(
            new PDO('sqlite::memory:'),
            'database',
            '',
            ['driver' => 'sqlite', 'name' => $name],
        );
    }

    /**
     * Get the last span recorded by the given transaction.
     */
    private function lastRecordedSpan(Span $transaction): Span
    {
        return last($transaction->getSpanRecorder()->getSpans());
    }
}
