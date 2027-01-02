<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use ErrorException;
use Hypervel\ConnectionPool\Exceptions\ConnectionException;
use Hypervel\Contracts\ConnectionPool\ConnectionPool;
use Hypervel\Contracts\Container\Container;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Redis\Pool\RedisPool;
use Hypervel\Support\Str;
use Redis;
use RedisException;
use SensitiveParameter;
use Throwable;

use function is_string;
use function strtoupper;
use function swoole_clear_error;

/**
 * Standard phpredis connection for standalone Redis and Sentinel.
 */
class PhpRedisConnection extends RedisConnection
{
    /**
     * Create a new PhpRedis connection instance.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(Container $container, ConnectionPool $pool, #[SensitiveParameter] array $config)
    {
        RedisRequirements::ensureClientSupported();

        parent::__construct($container, $pool, $config);

        $this->reconnect();
    }

    /**
     * Reconnect to Redis.
     *
     * @throws RedisException
     * @throws ConnectionException
     */
    public function reconnect(): bool
    {
        try {
            $database = $this->selectedDatabase();
            $generation = $this->prepareConnectionAttempt();

            try {
                $redis = $this->connectClient($database);
            } catch (Throwable $exception) {
                if ($cancellation = RedisCancellation::cancellationFrom(
                    $exception,
                    'Connecting to Redis was canceled.',
                )) {
                    throw $cancellation;
                }

                // Skip retries in a canceled coroutine even when the failure itself
                // carries no evidence of cancellation.
                if (Coroutine::causedByCancellation($exception)
                    || EngineCoroutine::isCanceled()
                    || ! $this->causedByLostConnection($exception)
                ) {
                    throw $exception;
                }

                $generation = $this->prepareConnectionAttempt();
                $redis = $this->connectClient($database);
            }

            if ($this->config['events'] && $this->container->bound('events')) {
                $this->eventDispatcher = $this->container->make('events');
            }

            if ($this->pool instanceof RedisPool && $generation !== $this->pool->primaryGeneration) {
                $this->closeClient($redis);

                throw new ConnectionException('The Redis primary changed while opening the connection.');
            }

            $this->primaryGeneration = $generation;
            $this->connection = $redis;
            $this->database = $database;
            $this->markReconnected();

            return true;
        } catch (Throwable $exception) {
            if ($cancellation = RedisCancellation::cancellationFrom(
                $exception,
                'Connecting to Redis was canceled.',
            )) {
                throw $cancellation;
            }

            throw $exception;
        }
    }

    private function prepareConnectionAttempt(): ?int
    {
        $generation = $this->pool instanceof RedisPool ? $this->pool->primaryGeneration : null;
        if ($generation !== $this->primaryGeneration && isset($this->connection)) {
            $this->close();
        }

        return $generation;
    }

    /**
     * Determine if the connection is to a Redis Cluster.
     */
    public function isCluster(): bool
    {
        return false;
    }

    /**
     * Determine if the underlying Redis client is in pipeline/multi mode.
     */
    protected function isQueueingMode(): bool
    {
        return isset($this->connection) && $this->connection->getMode() !== Redis::ATOMIC;
    }

    /**
     * Translate flush modes to PhpRedis's optional $sync argument.
     *
     * @return array{string, array<array-key, mixed>}
     */
    protected function prepareFlushdb(mixed ...$arguments): array
    {
        return ['flushdb', match (strtoupper((string) ($arguments[0] ?? null))) {
            'ASYNC' => [false],
            'SYNC' => [true],
            default => $arguments,
        }];
    }

    /**
     * Flush the selected Redis database.
     */
    protected function callFlushdb(mixed ...$arguments): mixed
    {
        [$method, $arguments] = $this->prepareFlushdb(...$arguments);

        return $this->connection->{$method}(...$arguments);
    }

    /**
     * Establish and configure a fresh standalone Redis client.
     *
     * @throws ConnectionException
     * @throws RedisException
     */
    protected function connectClient(int $database): Redis
    {
        swoole_clear_error();

        if ($this->config['sentinel']['enabled'] ?? false) {
            return $this->createRedisSentinel($database);
        }

        return $this->configureClient($this->createRedis($this->config), $database);
    }

    private function configureClient(Redis $redis, int $database): Redis
    {
        try {
            $this->setOptions($redis);

            $auth = $this->config['password'];
            if ($auth !== null && $auth !== '') {
                $username = $this->config['username'];
                $credentials = $username !== null && $username !== '' && is_string($auth)
                    ? [$username, $auth]
                    : $auth;

                if ($redis->auth($credentials) !== true) {
                    throw new ConnectionException(
                        "Failed to authenticate Redis connection [{$this->getName()}]."
                    );
                }
            }

            if ($database !== 0 && $redis->select($database) !== true) {
                throw new ConnectionException(
                    "Failed to select Redis database [{$database}] on connection [{$this->getName()}]."
                );
            }

            $name = $this->config['name'];
            if ($name !== null && $name !== '' && $redis->client('SETNAME', $name) !== true) {
                throw new ConnectionException(
                    "Failed to set Redis client name [{$name}] on connection [{$this->getName()}]."
                );
            }

            return $redis;
        } catch (Throwable $exception) {
            // closeClient() calls swoole_clear_error() before closing, which would
            // hide a non-throwing cancellation from reconnect().
            if (! Coroutine::causedByCancellation($exception) && ! EngineCoroutine::isCanceled()) {
                $this->closeClient($redis);
            }

            throw $exception;
        }
    }

    /**
     * Determine if the given exception was caused by a lost connection to the Redis server.
     */
    protected function causedByLostConnection(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException && $exception->getPrevious() !== null) {
            $exception = $exception->getPrevious();
        }

        if (! $exception instanceof RedisException && ! $exception instanceof ErrorException) {
            return false;
        }

        return Str::contains($exception->getMessage(), [
            'went away',
            'socket error on read socket',
            'Error while reading',
            'read error on connection',
            'READONLY',
            'Connection lost',
            'Connection closed',
            'Connection reset by peer',
            'Broken pipe',
        ]);
    }

    /**
     * Create a redis connection.
     *
     * @param array<string, mixed> $config
     * @throws ConnectionException
     * @throws RedisException
     */
    protected function createRedis(#[SensitiveParameter] array $config): Redis
    {
        $parameters = [
            $config['scheme'] === null ? $config['host'] : "{$config['scheme']}://{$config['host']}",
            $config['port'],
            $config['timeout'],
            null,
            0, // Hypervel applies the complete retry policy through setOptions().
            $config['options']['read_timeout'],
        ];

        if ($config['context'] !== []) {
            $parameters[] = ['stream' => $config['context']];
        }

        // The pool owns connection reuse, so use a nonpersistent connection.
        $redis = new PhpRedisClient;
        if (! $redis->connect(...$parameters)) {
            throw new ConnectionException('Connection reconnect failed.');
        }

        return $redis;
    }

    /**
     * Create a redis sentinel connection.
     *
     * @throws ConnectionException
     */
    protected function createRedisSentinel(int $database): Redis
    {
        try {
            return $this->container->make(RedisSentinelFactory::class)->connectToMaster(
                $this->config,
                fn (string $host, int $port): Redis => $this->configureClient(
                    $this->createRedis(['host' => $host, 'port' => $port] + $this->config),
                    $database,
                ),
            );
        } catch (Throwable $exception) {
            if ($cancellation = RedisCancellation::cancellationFrom(
                $exception,
                'Connecting to Redis through Sentinel was canceled.',
            )) {
                throw $cancellation;
            }

            throw new ConnectionException(
                'Connection reconnect failed: ' . $exception->getMessage(),
                previous: $exception,
            );
        }
    }
}
