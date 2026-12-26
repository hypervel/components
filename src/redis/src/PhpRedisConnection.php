<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use ErrorException;
use Hypervel\ConnectionPool\Exceptions\ConnectionException;
use Hypervel\Contracts\ConnectionPool\ConnectionPool;
use Hypervel\Contracts\Container\Container;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Support\Str;
use InvalidArgumentException;
use Redis;
use RedisException;
use SensitiveParameter;
use Throwable;

use function is_array;
use function is_string;
use function parse_url;
use function strcasecmp;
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
            $database = ! $this->invalid
                && isset($this->connection)
                && $this->connection instanceof Redis
                && $this->connection->isConnected()
                ? $this->connection->getDBNum()
                : ($this->database ?? $this->config['database']);

            try {
                $redis = $this->connectClient($database);
            } catch (Throwable $exception) {
                if ($cancellation = RedisCancellation::cancellationFrom(
                    $exception,
                    'Connecting to Redis was canceled.',
                )) {
                    throw $cancellation;
                }

                // A non-throwing cancel during setup I/O can clear the socket error while marking
                // the coroutine canceled.
                if (Coroutine::causedByCancellation($exception)
                    || EngineCoroutine::isCanceled()
                    || ! $this->causedByLostConnection($exception)
                ) {
                    throw $exception;
                }

                $redis = $this->connectClient($database);
            }

            $this->connection = $redis;
            $this->database = $database;
            $this->markReconnected();

            if ($this->config['events'] && $this->container->bound('events')) {
                $this->eventDispatcher = $this->container->make('events');
            }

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

        $sentinel = $this->config['sentinel']['enabled'] ?? false;

        $redis = $sentinel
            ? $this->createRedisSentinel()
            : $this->createRedis($this->config);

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
            // Native close must not start while cancellation is unwinding, and must not clear
            // the socket error before reconnect() classifies a native phpredis cancellation.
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
            $this->formatHost($config),
            $config['port'],
            $config['timeout'],
            null,
            0, // Hypervel applies the complete retry policy through setOptions().
            $config['read_timeout'],
        ];

        if ($config['context'] !== []) {
            $parameters[] = $this->normalizeContext($config['context']);
        }

        // REMOVED: Native persistent/persistent_id options; the pool owns connection reuse.
        $redis = new PhpRedisClient;
        if (! $redis->connect(...$parameters)) {
            throw new ConnectionException('Connection reconnect failed.');
        }

        return $redis;
    }

    /**
     * Format the host using the scheme if available.
     *
     * @param array<string, mixed> $config
     */
    protected function formatHost(#[SensitiveParameter] array $config): string
    {
        $host = $config['host'] ?? null;

        if (! is_string($host) || $host === '') {
            throw new InvalidArgumentException('Redis host must be a non-empty string.');
        }

        $hostScheme = parse_url($host, PHP_URL_SCHEME);

        if (isset($config['scheme'])) {
            if (is_string($hostScheme)) {
                if (strcasecmp($hostScheme, $config['scheme']) !== 0) {
                    throw new InvalidArgumentException(
                        'The scheme configured in the Redis host option must match the scheme option.'
                    );
                }

                return $host;
            }

            return Str::start($host, "{$config['scheme']}://");
        }

        return $host;
    }

    /**
     * Normalize the SSL context for a standalone Redis connection.
     *
     * Redis::connect() expects the context as ['stream' => ['verify_peer' => false, ...]].
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    protected function normalizeContext(#[SensitiveParameter] array $context): array
    {
        if (isset($context['stream'])) {
            return $context;
        }

        if (isset($context['ssl']) && is_array($context['ssl'])) {
            return ['stream' => $context['ssl']];
        }

        return ['stream' => $context];
    }

    /**
     * Create a redis sentinel connection.
     *
     * @throws ConnectionException
     */
    protected function createRedisSentinel(): Redis
    {
        try {
            [$host, $port] = $this->container
                ->make(RedisSentinelFactory::class)
                ->resolveMaster($this->config);

            $redis = $this->createRedis([
                'scheme' => $this->config['scheme'],
                'host' => $host,
                'port' => $port,
                'timeout' => $this->config['timeout'],
                'read_timeout' => $this->config['read_timeout'],
                'context' => $this->config['context'],
            ]);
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

        return $redis;
    }
}
