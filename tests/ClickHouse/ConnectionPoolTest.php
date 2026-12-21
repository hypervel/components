<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Generator;
use Hypervel\ClickHouse\ClickHouseServiceProvider;
use Hypervel\ClickHouse\Client\ChunkStream;
use Hypervel\ClickHouse\Client\Stream;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Events\QueryCompleted;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Database\StreamClosedException;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Sleep;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Http\Server;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Throwable;
use WeakReference;

use function array_column;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function Hypervel\Coroutine\parallel;
use function json_encode;
use function str_repeat;
use function str_starts_with;
use function usleep;

class ConnectionPoolTest extends TestCase
{
    /**
     * Register the real database extension.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [ClickHouseServiceProvider::class];
    }

    /**
     * Keep a single real pool slot so release and reuse are observable.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('database.connections.clickhouse', [
            'driver' => 'clickhouse',
            'host' => '127.0.0.1',
            'database' => 'analytics',
            'username' => 'default',
            'password' => '',
            'connect_timeout' => 2.0,
            'timeout' => 5.0,
            'pool' => [
                'testing_enabled' => true,
                'min_retained_connections' => 0,
                'max_connections' => 1,
                'heartbeat_interval' => null,
                'wait_timeout' => 2.0,
            ],
        ]);
        $app->make('config')->set('database.connections.sessions', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'pool' => ['testing_enabled' => true, 'max_connections' => 1],
        ]);
    }

    #[DataProvider('transferStates')]
    public function testPoolReleaseClosesRetainedStreamsBeforeReusingTheirConnection(bool $transferCompleted): void
    {
        $release = new Channel(1);
        $killed = [];
        $versions = 0;
        $server = new Server('127.0.0.1', 0);
        $server->handle('/', static function (Request $request, Response $response) use ($release, $transferCompleted, &$killed, &$versions): void {
            if ($request->rawContent() === 'SELECT version() FORMAT TabSeparatedRaw') {
                ++$versions;
                $response->end("26.11.17.11\n");

                return;
            }

            if (str_starts_with($request->post['query'] ?? '', 'KILL QUERY')) {
                $killed[] = $request->post['param_p0'];
                $release->push(true, 1);
                $response->end('');

                return;
            }

            $packets = '{"meta":[{"name":"id","type":"UInt64"}]}' . "\n"
                . '{"row":["1"]}' . "\n" . '{"row":["2"]}' . "\n";

            if ($transferCompleted || $request->get['query_id'] !== 'retained') {
                $response->end($packets);

                return;
            }

            $response->write($packets);
            $release->pop(5);
            $response->close();
        });
        $serverId = Coroutine::create(static fn (): bool => $server->start());
        config(['database.connections.clickhouse.port' => $server->port]);
        $stream = null;
        $iterator = null;
        $completed = [];
        $executed = [];
        $events = $this->app->make('events');
        $events->listen(QueryCompleted::class, static function (QueryCompleted $event) use (&$completed): void {
            $completed[] = $event;
        });
        $events->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$executed): void {
            $executed[] = $event;
        });

        try {
            [$connection] = parallel([
                function () use (&$stream, &$iterator, $transferCompleted): Connection {
                    $connection = ClickHouse::connection();
                    $this->assertSame($connection, DB::connection('clickhouse'));
                    $stream = $connection->selectStream('SELECT id', options: QueryOptions::make()->queryId('retained'));
                    $iterator = $stream->getIterator();
                    $iterator->rewind();
                    $this->assertSame('1', $iterator->current()->id);

                    if ($transferCompleted) {
                        // A delivered row can resume this coroutine before curl returns.
                        $context = (new ReflectionProperty(Stream::class, 'context'))->getValue($stream);
                        $producerId = (new ReflectionProperty(ChunkStream::class, 'producerId'))->getValue($context->chunks);

                        if (Coroutine::exists($producerId)) {
                            $this->assertTrue(Coroutine::join([$producerId], 5));
                        }

                        $this->assertTrue($context->response->transferCompleted);
                    }

                    return $connection;
                },
            ]);

            $pool = $this->app->make(PoolManager::class)->pool('clickhouse');
            $this->assertSame(1, $pool->getManagedCount());
            $this->assertSame(1, $pool->getIdleCount());
            $this->assertSame($transferCompleted ? [] : ['retained'], $killed);
            $this->assertSame([], $completed);
            $this->assertSame([], $executed);
            $this->assertFalse($stream->completed());

            try {
                $iterator->next();
                $this->fail('A retained iterator must not deliver buffered rows after pool release.');
            } catch (StreamClosedException) {
                $this->assertSame(0, $connection->getErrorCount());
            }

            // Each owner gets its own logical connection over the reused physical transport.
            $this->assertNotSame($connection, ClickHouse::connection());
            $this->assertSame('1', ClickHouse::scalar('SELECT id'));
            $this->assertCount(1, $completed);
            $this->assertCount(1, $executed);
            $this->assertSame(1, $versions);
        } finally {
            $release->close();

            try {
                $stream?->close();
                $this->app->make(PoolManager::class)->purge('clickhouse');
            } finally {
                $server->shutdown();

                if (Coroutine::exists($serverId)) {
                    $this->assertTrue(Coroutine::join([$serverId], 5));
                }
            }
        }
    }

    /**
     * Exercise both queued packets and a still-running physical transfer.
     */
    public static function transferStates(): iterable
    {
        yield 'completed transport with unread rows' => [true];
        yield 'active transport' => [false];
    }

    #[DataProvider('writeEndpoints')]
    public function testIdleConnectionsReturnTheirSlotUnlessWritesNeedTheirEndpoint(array $hosts, bool $retained): void
    {
        $versions = 0;
        $server = new Server('127.0.0.1', 0);
        $server->handle('/', static function (Request $request, Response $response) use (&$versions): void {
            if ($request->rawContent() === 'SELECT version() FORMAT TabSeparatedRaw') {
                ++$versions;
                $response->end("26.11.17.11\n");

                return;
            }

            $response->end('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["1"]}' . "\n");
        });
        $serverId = Coroutine::create(static fn (): bool => $server->start());
        config(['database.connections.clickhouse.port' => $server->port, 'database.connections.clickhouse.host' => $hosts]);
        $pool = $this->app->make(PoolManager::class)->pool('clickhouse');

        try {
            $connection = ClickHouse::connection();
            $this->assertSame('1', $connection->scalar('SELECT id'));
            DB::releaseIdleConnections();
            $this->assertSame(1, $pool->getIdleCount());

            $this->assertSame(['1'], parallel([static fn (): string => ClickHouse::connection()->scalar('SELECT id')]));

            $connection->statement('INSERT INTO events VALUES (1)');
            $connection->usingReadPdo(fn () => DB::releaseIdleConnections());
            $this->assertSame($retained ? 0 : 1, $pool->getIdleCount());

            DB::releaseIdleConnections();
            $this->assertSame($retained ? 0 : 1, $pool->getIdleCount());

            $connection->forgetRecordModificationState();
            DB::releaseIdleConnections();
            $this->assertSame(1, $pool->getIdleCount());
            $this->assertSame(1, $versions);
        } finally {
            try {
                $this->app->make(PoolManager::class)->purge('clickhouse');
            } finally {
                $server->shutdown();

                if (Coroutine::exists($serverId)) {
                    $this->assertTrue(Coroutine::join([$serverId], 5));
                }
            }
        }
    }

    /**
     * Provide write candidates on one endpoint and on two different endpoints.
     */
    public static function writeEndpoints(): iterable
    {
        yield 'one write endpoint' => [['127.0.0.1'], false];
        yield 'two write endpoints' => [['127.0.0.1', 'localhost'], true];
    }

    public function testConsumersReturnIdleSessionsWhileWaitingForMoreOfTheResponse(): void
    {
        $continue = new Channel(1);
        $this->withServer(static function (Request $request, Response $response) use ($continue): void {
            $response->write('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["1"]}' . "\n");

            if ($continue->pop(5) === true) {
                $response->write('{"row":["2"]}' . "\n");
            }

            $response->end();
        }, function () use ($continue): void {
            $sessions = $this->app->make(PoolManager::class)->pool('sessions');
            $borrowed = null;
            $ids = [];
            $observer = null;

            try {
                foreach (ClickHouse::connection()->selectStream('SELECT id') as $row) {
                    $ids[] = $row->id;

                    if ($row->id === '1') {
                        DB::connection('sessions')->selectOne('select 1');
                        $observer = Coroutine::create(static function () use ($sessions, $continue, &$borrowed): void {
                            // Let the consumer reach its wait for the next chunk.
                            usleep(50000);
                            $borrowed = $sessions->getBorrowedCount();
                            $continue->push(true);
                        });
                    }
                }
            } finally {
                if ($observer !== null) {
                    Coroutine::join([$observer], 1);
                }
            }

            $this->assertSame(['1', '2'], $ids);
            $this->assertSame(0, $borrowed);
        });
    }

    public function testConsumersReturnIdleSessionsWhileAnotherCloserCancelsTheQuery(): void
    {
        $killStarted = new Channel(1);
        $finish = new Channel(1);
        $this->withServer(static function (Request $request, Response $response) use ($killStarted, $finish): void {
            if (str_starts_with($request->post['query'] ?? '', 'KILL QUERY')) {
                $killStarted->push(true);
            } else {
                $response->write('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["1"]}' . "\n");
            }

            $finish->pop(5);
            $response->end('');
        }, function () use ($killStarted, $finish): void {
            $sessions = $this->app->make(PoolManager::class)->pool('sessions');
            $stream = ClickHouse::connection()->selectStream('SELECT id');
            $borrowed = null;
            $coroutineIds = [];

            try {
                foreach ($stream as $row) {
                    DB::connection('sessions')->selectOne('select 1');
                    $coroutineIds[] = Coroutine::create(static fn () => $stream->close());
                    $this->assertTrue($killStarted->pop(5));
                    $coroutineIds[] = Coroutine::create(static function () use ($sessions, $finish, &$borrowed): void {
                        // Let the consumer reach its wait for the other closer.
                        usleep(50000);
                        $borrowed = $sessions->getBorrowedCount();
                        $finish->close();
                    });
                }

                $this->fail('The closed stream must not finish normally.');
            } catch (StreamClosedException) {
                $this->assertSame(0, $borrowed);
            } finally {
                $finish->close();
                Coroutine::join($coroutineIds, 5);
            }
        });
    }

    #[DataProvider('uploadSources')]
    public function testUploadSourcesRunInTheConsumerAndReturnTheirSessionsBetweenChunks(bool $callerConnection): void
    {
        $this->withServer(static function (Request $request, Response $response): void {
            $response->header('X-ClickHouse-Summary', '{"written_rows":"2"}');
            $response->end('');
        }, function () use ($callerConnection): void {
            $sessions = $this->app->make(PoolManager::class)->pool('sessions');
            $connection = $callerConnection ? DB::connection('sessions') : null;
            $observed = [];
            CoroutineContext::set('__clickhouse_test.owner', 'consumer');

            ClickHouse::table('events')->insertRows(static function () use ($connection, $sessions, &$observed): Generator {
                foreach ([1, 2] as $id) {
                    $observed[] = [Coroutine::id(), CoroutineContext::get('__clickhouse_test.owner'), $sessions->getBorrowedCount()];
                    ($connection ?? DB::connection('sessions'))->selectOne('select 1');

                    // Each row fills an upload chunk, so every row is a separate demand.
                    yield ['id' => $id, 'label' => str_repeat('x', 65536)];
                }
            });

            $this->assertSame([Coroutine::id(), Coroutine::id()], array_column($observed, 0));
            $this->assertSame(['consumer', 'consumer'], array_column($observed, 1));

            // The session queried for the first row is returned before the producer demands the second.
            $this->assertSame(0, $observed[1][2]);
        });
    }

    /**
     * Provide a source that resolves its connection when advanced and one built on the caller's connection.
     */
    public static function uploadSources(): iterable
    {
        yield 'source resolves its connection' => [false];
        yield 'source uses the caller connection' => [true];
    }

    public function testControlRequestsKeepTheirConnectionAndReturnOtherSessions(): void
    {
        $observed = [];
        $killSettings = [];
        $this->withServer(function (Request $request, Response $response) use (&$observed, &$killSettings): void {
            $observed[] = [
                $this->app->make(PoolManager::class)->pool('sessions')->getBorrowedCount(),
                $this->app->make(PoolManager::class)->pool('clickhouse')->getBorrowedCount(),
            ];

            if (str_starts_with($request->post['query'] ?? '', 'KILL QUERY')) {
                $killSettings[] = $request->get['kill_throw_if_noop'] ?? null;
            }

            $response->status($request->server['request_uri'] === '/ping' ? 503 : 200);
            $response->end('');
        }, function () use (&$observed, &$killSettings): void {
            config(['database.connections.clickhouse.settings' => ['kill_throw_if_noop' => 1]]);
            $connection = ClickHouse::connection();
            DB::connection('sessions')->selectOne('select 1');

            $this->assertTrue($connection->cancelQuery('running'));
            $this->assertSame(['0'], $killSettings);
            $this->assertSame([[0, 1]], $observed);

            // The control request opened the transport, so the health check reaches the unhealthy server.
            DB::connection('sessions')->selectOne('select 1');
            $this->assertFalse($connection->ping());
            $this->assertSame([[0, 1], [0, 1]], $observed);

            $connection->session(function (): void {
                DB::releaseIdleConnections();
                $this->assertSame(1, $this->app->make(PoolManager::class)->pool('clickhouse')->getBorrowedCount());
            });
        });
    }

    public function testAnEndedConnectionIsFreedWithoutTheCycleCollector(): void
    {
        $this->withServer(static function (Request $request, Response $response): void {
            $response->end('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["1"]}' . "\n");
        }, function (): void {
            $garbageCollectionEnabled = gc_enabled();
            gc_disable();

            try {
                [$reference] = parallel([static function (): WeakReference {
                    $connection = ClickHouse::connection();
                    $connection->scalar('SELECT id');

                    return WeakReference::create($connection);
                }]);

                $this->assertNull($reference->get());
            } finally {
                if ($garbageCollectionEnabled) {
                    gc_enable();
                }
            }
        });
    }

    public function testMutationPollingReturnsListenerSessionsBeforeItsBackoff(): void
    {
        $polls = 0;
        $this->withServer(static function (Request $request, Response $response) use (&$polls): void {
            $columns = [];

            foreach (['mutation_id', 'database', 'table', 'command', 'create_time', 'finish_time', 'parts_to_do', 'is_done', 'is_killed', 'latest_failed_part', 'latest_fail_time', 'latest_fail_reason', 'latest_fail_error_code_name'] as $name) {
                $columns[] = ['name' => $name, 'type' => match ($name) {
                    'parts_to_do' => 'Int32',
                    'is_done', 'is_killed' => 'UInt8',
                    default => 'String',
                }];
            }

            $row = ['mutation_7.txt', 'analytics', 'events', 'UPDATE score = 42', '2026-09-07 15:00:00', '1970-01-01 00:00:00', 0, (int) (++$polls > 1), 0, '', '1970-01-01 00:00:00', '', ''];
            $response->end(json_encode(['meta' => $columns]) . "\n" . json_encode(['row' => $row]) . "\n");
        }, function () use (&$polls): void {
            $sessions = $this->app->make(PoolManager::class)->pool('sessions');
            $borrowed = [];
            $this->app->make('events')->listen(QueryExecuted::class, static function (QueryExecuted $event): void {
                if ($event->connectionName === 'clickhouse') {
                    DB::connection('sessions')->selectOne('select 1');
                }
            });
            Sleep::fake();
            Sleep::whenFakingSleep(static function () use ($sessions, &$borrowed): void {
                $borrowed[] = $sessions->getBorrowedCount();
            });

            try {
                ClickHouse::connection()->getSchemaBuilder()->waitForMutation('events', 'mutation_7.txt', 5);
            } finally {
                Sleep::fake(false);
            }

            $this->assertSame(2, $polls);
            $this->assertSame([0], $borrowed);
        });
    }

    /**
     * Serve version probes and pass other requests to the handler while the callback runs.
     *
     * @param Closure(Request, Response): void $handler
     * @param Closure(): void $callback
     */
    protected function withServer(Closure $handler, Closure $callback): void
    {
        $server = new Server('127.0.0.1', 0);
        $server->handle('/', static function (Request $request, Response $response) use ($handler): void {
            if ($request->rawContent() === 'SELECT version() FORMAT TabSeparatedRaw') {
                $response->end("26.11.17.11\n");

                return;
            }

            $handler($request, $response);
        });
        $serverId = Coroutine::create(static fn (): bool => $server->start());
        config(['database.connections.clickhouse.port' => $server->port]);

        try {
            $callback();
        } finally {
            try {
                $this->app->make(PoolManager::class)->purge('clickhouse');
            } finally {
                $server->shutdown();

                if (Coroutine::exists($serverId)) {
                    $this->assertTrue(Coroutine::join([$serverId], 5));
                }
            }
        }
    }

    #[DataProvider('cancellationModes')]
    public function testCleanupCancellationPreventsThePoolFromReusingTheConnection(bool $throwException): void
    {
        $entered = new Channel(1);
        $release = new Channel(1);
        $versions = 0;
        $server = new Server('127.0.0.1', 0);
        $server->handle('/', static function (Request $request, Response $response) use ($entered, $release, &$versions): void {
            if ($request->rawContent() === 'SELECT version() FORMAT TabSeparatedRaw') {
                ++$versions;
                $response->end("26.11.17.11\n");

                return;
            }

            if (str_starts_with($request->post['query'] ?? '', 'KILL QUERY')) {
                $entered->push(true, 1);
                $release->pop(5);
                $response->close();

                return;
            }

            $packets = '{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["1"]}' . "\n";

            if ($request->get['query_id'] === 'retained') {
                $response->write($packets);
                $release->pop(5);
                $response->close();
            } else {
                $response->end($packets);
            }
        });
        $serverId = Coroutine::create(static fn (): bool => $server->start());
        config(['database.connections.clickhouse.port' => $server->port]);
        $pool = $this->app->make(PoolManager::class)->pool('clickhouse');
        $borrowed = $pool->borrow();
        $stream = null;
        $cleanupId = null;
        $failure = null;

        try {
            $connection = $borrowed->getConnection();
            $stream = $connection->selectStream('SELECT id', options: QueryOptions::make()->queryId('retained'));
            $iterator = $stream->getIterator();
            $iterator->rewind();
            $this->assertSame('1', $iterator->current()->id);
            $context = (new ReflectionProperty(Stream::class, 'context'))->getValue($stream);
            $producerId = (new ReflectionProperty(ChunkStream::class, 'producerId'))->getValue($context->chunks);
            $cleanupId = Coroutine::create(static function () use ($borrowed, &$failure): void {
                try {
                    $borrowed->release();
                } catch (Throwable $exception) {
                    $failure = $exception;
                }
            });
            $borrowed = null;
            $this->assertTrue($entered->pop(5));
            $this->assertTrue(EngineCoroutine::cancelById($cleanupId, $throwException));

            if (Coroutine::exists($cleanupId)) {
                $this->assertTrue(Coroutine::join([$cleanupId], 5));
            }

            $this->assertInstanceOf(CanceledException::class, $failure);
            $this->assertFalse(Coroutine::exists($producerId));
            $this->assertTrue($context->closed);
            $this->assertNull($context->chunks);
            $this->assertFalse($stream->completed());

            $borrowed = $pool->borrow();
            $replacement = $borrowed->getConnection();
            $this->assertNotSame($connection, $replacement);
            $this->assertSame('1', $replacement->scalar('SELECT id'));
            $this->assertSame(2, $versions);
            $this->assertSame(1, $pool->getManagedCount());
        } finally {
            $release->close();
            $entered->close();

            try {
                if ($cleanupId !== null && Coroutine::exists($cleanupId)) {
                    $this->assertTrue(Coroutine::join([$cleanupId], 5));
                }

                $stream?->close();
                $borrowed?->release();
                $this->app->make(PoolManager::class)->purge('clickhouse');
            } finally {
                $server->shutdown();

                if (Coroutine::exists($serverId)) {
                    $this->assertTrue(Coroutine::join([$serverId], 5));
                }
            }
        }
    }

    /**
     * Exercise cancellation during the real pool's release path.
     */
    public static function cancellationModes(): iterable
    {
        yield 'return mode' => [false];
        yield 'exception mode' => [true];
    }
}
