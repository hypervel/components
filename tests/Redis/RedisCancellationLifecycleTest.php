<?php

declare(strict_types=1);

namespace Hypervel\Tests\Redis;

use Closure;
use Hypervel\ConnectionPool\Exceptions\ConnectionException;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine;
use Hypervel\Redis\Events\CommandExecuted;
use Hypervel\Redis\Events\CommandFailed;
use Hypervel\Redis\PhpRedisClusterClient;
use Hypervel\Redis\Pool\PoolManager;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisProxy;
use Hypervel\Support\Facades\Redis as RedisFacade;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Redis\Fixtures\RespServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Redis;
use RedisException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_replace;
use function feof;
use function fread;
use function fwrite;
use function implode;
use function is_string;
use function phpversion;
use function sprintf;
use function str_contains;
use function stream_set_timeout;
use function usleep;
use function version_compare;

class RedisCancellationLifecycleTest extends TestCase
{
    #[TestWith([true], 'throwing cancellation')]
    #[TestWith([false], 'non-throwing cancellation')]
    public function testBlockedCommandCancellationInvalidatesAndReturnsTheLease(bool $throwException): void
    {
        $server = new RespServer;
        $commandReceived = new Channel(1);
        $releaseServer = new Channel(1);
        $server->start(function ($client) use ($commandReceived, $releaseServer): void {
            // Queue a partial reply so cancellation interrupts the bulk read, where PhpRedis 6.3 preserves the socket error.
            fwrite($client, '$4' . "\r\nab");
            $command = fread($client, 4096);

            $this->assertIsString($command);
            $this->assertStringContainsString('GET', $command);
            $commandReceived->push(true);
            $releaseServer->pop(2.0);
        });

        [$host, $port] = $server->hostAndPort();
        $connectionName = 'canceled_command';
        $this->configureConnection($connectionName, $host, $port);
        $executed = 0;
        $failed = 0;
        RedisFacade::listen(static function (CommandExecuted $event) use (&$executed): void {
            ++$executed;
        });
        RedisFacade::listenForFailures(static function (CommandFailed $event) use (&$failed): void {
            ++$failed;
        });
        $connection = RedisFacade::connection($connectionName);
        $pool = $this->app->make(PoolManager::class)->pool($connectionName);
        // The one-connection pool establishes the only socket accepted by the test server,
        // then the canceled command reuses it.
        $eventConnection = $pool->borrow();

        try {
            $this->assertInstanceOf(RedisConnection::class, $eventConnection);
            $this->assertNotNull($eventConnection->getEventDispatcher());
        } finally {
            $pool->release($eventConnection);
        }

        try {
            $exception = $this->cancelAfter(
                static fn () => $connection->get('blocked'),
                $commandReceived,
                $throwException,
            );

            $this->assertCancellation('Executing Redis command [get] was canceled.', $exception, $throwException);
            $this->assertSame(0, $executed);
            $this->assertSame($exception instanceof CanceledException ? 0 : 1, $failed);

            // The pool already owns this lease, so cancellation returns it invalidated.
            $this->assertSame(1, $pool->getManagedCount());
            $this->assertSame(1, $pool->getIdleCount());
            $pooledConnection = $pool->borrow();

            try {
                $this->assertInstanceOf(RedisConnection::class, $pooledConnection);
                $this->assertFalse($pooledConnection->check());
            } finally {
                $pool->release($pooledConnection);
            }
        } finally {
            $releaseServer->push(true);

            try {
                $server->wait();
            } finally {
                $this->app->make(PoolManager::class)->purge($connectionName);
            }
        }
    }

    #[TestWith([true], 'throwing cancellation')]
    #[TestWith([false], 'non-throwing cancellation')]
    public function testBlockedSelectCancellationRepairsPoolCapacity(bool $throwException): void
    {
        $server = new RespServer;
        $selectReceived = new Channel(1);
        $releaseServer = new Channel(1);
        $server->start(function ($client) use ($selectReceived, $releaseServer): void {
            $command = fread($client, 4096);

            $this->assertIsString($command);
            $this->assertStringContainsString('SELECT', $command);
            $selectReceived->push(true);
            $releaseServer->pop(2.0);
        });

        [$host, $port] = $server->hostAndPort();
        $connectionName = 'canceled_select';
        $this->configureConnection($connectionName, $host, $port, ['database' => 1]);
        $connection = RedisFacade::connection($connectionName);
        $pool = $this->app->make(PoolManager::class)->pool($connectionName);

        try {
            try {
                $exception = $this->cancelAfter(
                    static fn () => $connection->get('blocked'),
                    $selectReceived,
                    $throwException,
                );

                if ($throwException) {
                    $this->assertInstanceOf(CanceledException::class, $exception);
                    $this->assertSame('Connecting to Redis was canceled.', $exception->getMessage());
                    $this->assertInstanceOf(RedisException::class, $exception->getPrevious());
                } else {
                    $this->assertInstanceOf(RedisException::class, $exception);
                }

                // Initial SELECT was canceled before admission, so the pool discards the lease.
                $this->assertSame(0, $pool->getManagedCount());
                $this->assertSame(0, $pool->getIdleCount());
            } finally {
                $releaseServer->push(true);
                $server->wait();
            }

            $capacityFailure = null;

            try {
                $pool->borrow();
            } catch (Throwable $throwable) {
                $capacityFailure = $throwable;
            }

            $this->assertTrue(
                $capacityFailure instanceof RedisException || $capacityFailure instanceof ConnectionException,
                sprintf(
                    'Expected the next checkout to reach the Redis transport, got [%s].',
                    $capacityFailure === null ? 'no exception' : $capacityFailure::class,
                ),
            );
        } finally {
            $this->app->make(PoolManager::class)->purge($connectionName);
        }
    }

    #[DataProvider('nativeClientOperations')]
    public function testNativeClientCancellationIsClassifiedAtItsBoundary(
        string $stallOn,
        Closure $operation,
        string $message,
        bool $throwException = true,
    ): void {
        $server = new RespServer;
        $entered = new Channel(1);
        $releaseServer = new Channel(1);
        $server->start(function ($client) use ($stallOn, $entered, $releaseServer): void {
            while (is_string($command = fread($client, 4096)) && $command !== '') {
                if (str_contains($command, $stallOn)) {
                    $entered->push(true);
                    $releaseServer->pop(2.0);

                    return;
                }

                fwrite($client, str_contains($command, 'MULTI') ? "+OK\r\n" : "+QUEUED\r\n");
            }
        });

        [$host, $port] = $server->hostAndPort();
        $connectionName = 'canceled_native_client';
        $this->configureConnection($connectionName, $host, $port);
        $redis = RedisFacade::connection($connectionName);

        try {
            $exception = $this->cancelAfter(static fn () => $operation($redis), $entered, $throwException);

            $this->assertCancellation($message, $exception, $throwException);

            $pool = $this->app->make(PoolManager::class)->pool($connectionName);
            $connection = $pool->borrow();

            try {
                $this->assertFalse($connection->check());
            } finally {
                $pool->release($connection);
            }
        } finally {
            $releaseServer->push(true);

            try {
                $server->wait();
            } finally {
                $this->app->make(PoolManager::class)->purge($connectionName);
            }
        }
    }

    /**
     * Provide native-client operations that wait outside command dispatch.
     */
    public static function nativeClientOperations(): iterable
    {
        return [
            'transaction exec' => [
                'EXEC',
                static fn (RedisProxy $redis) => $redis->transaction(static fn (Redis $client) => $client->set('key', 'value')),
                'Executing the Redis transaction was canceled.',
            ],
            'held pipeline exec' => [
                'SET',
                static fn (RedisProxy $redis) => $redis->withConnection(
                    static fn (RedisConnection $connection) => $connection->pipeline()->set('key', 'value')->exec(),
                ),
                'Using a Redis connection was canceled.',
            ],
            'non-throwing cancellation during pipeline read' => [
                'PING',
                static fn (RedisProxy $redis) => $redis->withConnection(
                    static fn (RedisConnection $connection) => $connection->pipeline()->rawCommand('PING')->exec(),
                ),
                'Executing the Redis transaction was canceled.',
                false,
            ],
            'non-throwing cancellation during held native read' => [
                'PING',
                static fn (RedisProxy $redis) => $redis->withConnection(
                    static fn (RedisConnection $connection) => $connection->client()->rawCommand('PING'),
                ),
                'Using a Redis connection was canceled.',
                false,
            ],
            'held discard' => [
                'DISCARD',
                static fn (RedisProxy $redis) => $redis->withConnection(static function (RedisConnection $connection): void {
                    $connection->multi();
                    $connection->discardTransaction();
                }),
                'Discarding the Redis transaction was canceled.',
            ],
        ];
    }

    public function testClusterExecClosesTheSocketAfterAnIncompleteReply(): void
    {
        $seed = new RespServer;
        $node = new RespServer;
        [, $port] = $node->hostAndPort();
        $seed->start(static function ($client) use ($port): void {
            fread($client, 4096);
            fwrite($client, "*1\r\n*3\r\n:0\r\n:16383\r\n*2\r\n$9\r\n127.0.0.1\r\n:{$port}\r\n");
        });
        $node->start(static function ($client): void {
            stream_set_timeout($client, 2);
            foreach (["+OK\r\n", "+QUEUED\r\n", "+QUEUED\r\n", "*2\r\n$3\r\none\r\n"] as $reply) {
                fread($client, 4096);
                fwrite($client, $reply);
            }

            // Leave the second reply pending until the client drops the socket.
            fread($client, 1);
            self::assertTrue(feof($client));
        });

        try {
            $redis = new PhpRedisClusterClient(null, [implode(':', $seed->hostAndPort())], 1.0, 0.2);
            $redis->multi()->get('{t}:one')->get('{t}:two');
            $this->assertFalse($redis->exec());
        } finally {
            try {
                $seed->wait();
            } finally {
                $node->wait(3.0);
            }
        }
    }

    public function testHandledNativeRefusalDoesNotTurnTheNextBorrowersMissIntoAFailure(): void
    {
        $server = new RespServer;
        $server->start(static function ($client): void {
            stream_set_timeout($client, 2);
            foreach (["-ERR max number of clients reached\r\n", "$5\r\nvalue\r\n", "$-1\r\n", "-ERR script failed\r\n"] as $reply) {
                if (fread($client, 4096) === '') {
                    break;
                }

                fwrite($client, $reply);
            }
        });

        [$host, $port] = $server->hostAndPort();
        $this->configureConnection('native_error', $host, $port);
        $redis = RedisFacade::connection('native_error');

        try {
            $redis->withConnection(function (RedisConnection $connection): void {
                $client = $connection->client();
                $this->assertFalse($client->get('key'));
                $this->assertSame('ERR max number of clients reached', $client->getLastError());
            });

            $this->assertSame('value', $redis->get('key'));
            $this->assertNull($redis->get('missing'));
            $this->assertFalse($redis->eval('invalid', 0));
            $this->assertSame('ERR script failed', $redis->getLastError());
        } finally {
            $this->app->make(PoolManager::class)->purge('native_error');
            $server->wait();
        }
    }

    public function testTransformedScanDoesNotReturnAnEmptyPageAfterATimeout(): void
    {
        $server = new RespServer;
        $server->start(static function ($client): void {
            stream_set_timeout($client, 2);
            self::assertStringContainsString('SCAN', fread($client, 4096));
            fwrite($client, '*');
            fread($client, 1);
            self::assertTrue(feof($client));
        });

        [$host, $port] = $server->hostAndPort();
        $connectionName = 'interrupted_scan';
        $this->configureConnection($connectionName, $host, $port, ['read_timeout' => 0.2]);

        try {
            $this->expectException(RedisException::class);
            RedisFacade::connection($connectionName)->scan(42);
        } finally {
            try {
                $server->wait(3.0);
            } finally {
                $this->app->make(PoolManager::class)->purge($connectionName);
            }
        }
    }

    public function testFailureAfterAHandledCancellationKeepsItsRedisException(): void
    {
        $server = new RespServer;
        $releaseServer = new Channel(1);
        $server->start(static function () use ($releaseServer): void {
            $releaseServer->pop(2.0);
        });

        [$host, $port] = $server->hostAndPort();
        $connectionName = 'stale_cancellation';
        $this->configureConnection($connectionName, $host, $port, [
            'options' => ['prefix' => '', 'serializer' => Redis::SERIALIZER_PHP],
        ]);
        $redis = RedisFacade::connection($connectionName);

        try {
            // Connect first, because connecting waits and would reset the cancellation state.
            $this->assertIsString($redis->_serialize('value'));
            $coroutine = Coroutine::id();
            Coroutine::create(static function () use ($coroutine): void {
                usleep(10000);
                Coroutine::cancelById($coroutine);
            });

            $this->assertFalse((new Channel(1))->pop(1.0));
            $this->assertTrue(Coroutine::isCanceled());

            // The unserialize failure doesn't wait, so the earlier cancellation must not claim it.
            $this->expectException(RedisException::class);

            $redis->_unserialize('corrupt');
        } finally {
            $releaseServer->push(true);

            try {
                $server->wait();
            } finally {
                $this->app->make(PoolManager::class)->purge($connectionName);
            }
        }
    }

    /**
     * Configure shared Redis options and one connection for a local test server.
     *
     * @param array<string, mixed> $overrides
     */
    private function configureConnection(string $name, string $host, int $port, array $overrides = []): void
    {
        $config = $this->app->make('config');
        $config->set('database.redis.options', []);
        $connection = [
            'url' => null,
            'host' => $host,
            'port' => $port,
            'username' => null,
            'password' => null,
            'database' => 0,
            'timeout' => 0.5,
            'read_timeout' => 5.0,
            'events' => true,
            'max_retries' => 0,
            'options' => ['prefix' => ''],
            'pool' => [
                'min_retained_connections' => 0,
                'max_connections' => 1,
                'connect_timeout' => 0.5,
                'wait_timeout' => 0.1,
                'heartbeat_interval' => null,
                'heartbeat_timeout' => 0.1,
                'max_idle_time' => 60.0,
                'max_lifetime' => null,
            ],
        ];

        $config->set("database.redis.{$name}", array_replace($connection, $overrides));
    }

    /**
     * Assert how a cancellation that interrupted a reply was reported.
     */
    private function assertCancellation(string $message, Throwable $exception, bool $throwException): void
    {
        // @TODO Remove the version check when the minimum PhpRedis version reaches 6.4.0. Since 6.4.0RC1, PhpRedis
        // closes the socket after a partial reply, which clears the error that identifies a non-throwing cancellation.
        if ($throwException || version_compare(phpversion('redis'), '6.4.0RC1', '<')) {
            $this->assertInstanceOf(CanceledException::class, $exception);
            $this->assertSame($message, $exception->getMessage());
            $this->assertInstanceOf(RedisException::class, $exception->getPrevious());
        } else {
            $this->assertInstanceOf(RedisException::class, $exception);
        }
    }

    /**
     * Cancel an operation after its native I/O boundary has been reached.
     */
    private function cancelAfter(callable $operation, Channel $entered, bool $throwException = true): Throwable
    {
        $result = new Channel(1);
        $coroutine = Coroutine::create(static function () use ($operation, $result): void {
            try {
                $operation();
                $result->push(true);
            } catch (Throwable $exception) {
                $result->push($exception);
            }
        });
        $enteredOperation = false;
        $cancellationRequested = false;

        try {
            $enteredOperation = $entered->pop(2.0);

            if ($enteredOperation) {
                $cancellationRequested = Coroutine::cancelById($coroutine->getId(), $throwException);
            }
        } finally {
            try {
                if (! $cancellationRequested && Coroutine::exists($coroutine->getId())) {
                    Coroutine::cancelById($coroutine->getId(), throwException: true);
                }
            } finally {
                Coroutine::join([$coroutine->getId()], 2.0);
            }
        }

        $this->assertTrue($enteredOperation);
        $this->assertTrue($cancellationRequested);
        $this->assertFalse(Coroutine::exists($coroutine->getId()));
        $outcome = $result->pop(2.0);
        $this->assertInstanceOf(Throwable::class, $outcome);

        return $outcome;
    }
}
