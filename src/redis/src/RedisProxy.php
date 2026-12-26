<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use BadMethodCallException;
use Closure;
use ErrorException;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Redis\Connection as ConnectionContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Redis\Events\CommandExecuted;
use Hypervel\Redis\Events\CommandFailed;
use Hypervel\Redis\Exceptions\InvalidRedisConnectionException;
use Hypervel\Redis\Limiters\ConcurrencyLimiterBuilder;
use Hypervel\Redis\Limiters\DurationLimiterBuilder;
use Hypervel\Redis\Pool\PoolManager;
use Hypervel\Redis\Subscriber\Subscriber;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use LogicException;
use Redis;
use RedisCluster;
use RedisClusterException;
use RedisException;
use SensitiveParameter;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function ctype_digit;
use function hrtime;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_null;
use function is_string;
use function round;
use function sprintf;
use function strtolower;
use function swoole_clear_error;

/**
 * Pool-aware Redis connection proxy.
 *
 * Each proxy represents a named Redis connection. Commands are executed by
 * checking out a connection from the pool, running the command, and releasing
 * the connection back. Context management ensures that stateful commands reuse
 * the same connection within a coroutine.
 *
 * @method bool|Redis discard()
 * @mixin RedisConnection
 */
class RedisProxy implements ConnectionContract
{
    /**
     * Methods that must be called while explicitly holding a pool connection.
     *
     * These methods must remain excluded from Redis facade generation.
     */
    private const array CONNECTION_BOUND_METHODS = [
        'auth',
        'check',
        'client',
        'clearwatchstate',
        'close',
        'connect',
        'discardtransaction',
        'getactiveconnection',
        'getconnection',
        'getcreatedat',
        'getlastreleasetime',
        'getlastusetime',
        'getshouldtransform',
        'heartbeatcheck',
        'invalidate',
        'isidleexpired',
        'islifetimeexpired',
        'masters',
        'pconnect',
        'reconnect',
        'release',
        'safescan',
        'setoption',
        'shouldtransform',
        'withoutscanprefix',
    ];

    /**
     * The coroutine context key for this connection's pinned pool connection.
     */
    private ?string $contextKey = null;

    /**
     * The coroutine context key for the coroutine owning deferred pool cleanup.
     */
    private ?string $deferredReleaseOwnerContextKey = null;

    /**
     * Create a new Redis proxy instance.
     */
    public function __construct(
        protected PoolManager $poolManager,
        protected string $poolName,
        protected RedisSentinelFactory $sentinelFactory,
    ) {
    }

    /**
     * Get the connection name.
     */
    public function getName(): string
    {
        return $this->poolName;
    }

    /**
     * Determine if this connection uses Redis Cluster.
     */
    public function isCluster(): bool
    {
        $config = $this->poolManager->pool($this->poolName)->getConfig();

        return $config['cluster']['enabled'] ?? false;
    }

    /**
     * Register a custom Redis connection macro.
     *
     * Macros persist for the worker lifetime and affect every Redis connection.
     */
    #[BootOnly]
    public function macro(string $name, callable $macro): void
    {
        RedisConnection::macro($name, $macro);
    }

    /**
     * Mix another object into the Redis connection.
     *
     * Registered macros persist for the worker lifetime and affect every Redis connection.
     */
    #[BootOnly]
    public function mixin(object $mixin, bool $replace = true): void
    {
        RedisConnection::mixin($mixin, $replace);
    }

    /**
     * Determine if a Redis connection macro is registered.
     */
    public function hasMacro(string $name): bool
    {
        return RedisConnection::hasMacro($name);
    }

    /**
     * Flush the registered Redis connection macros.
     *
     * Concurrent coroutines may resolve different methods during a flush.
     */
    #[BootOrTestsOnly]
    public function flushMacros(): void
    {
        RedisConnection::flushMacros();
    }

    /**
     * Scan keys matching a pattern.
     */
    public function scan(mixed $cursor, mixed ...$arguments): mixed
    {
        return $this->__call('scan', [$cursor, ...$arguments]);
    }

    /**
     * Scan hash fields matching a pattern.
     */
    public function hScan(mixed $key, mixed $cursor, mixed ...$arguments): mixed
    {
        return $this->__call('hScan', [$key, $cursor, ...$arguments]);
    }

    /**
     * Scan sorted set members matching a pattern.
     */
    public function zScan(mixed $key, mixed $cursor, mixed ...$arguments): mixed
    {
        return $this->__call('zScan', [$key, $cursor, ...$arguments]);
    }

    /**
     * Scan set members matching a pattern.
     */
    public function sScan(mixed $key, mixed $cursor, mixed ...$arguments): mixed
    {
        return $this->__call('sScan', [$key, $cursor, ...$arguments]);
    }

    /**
     * Execute commands in a pipeline.
     *
     * @param null|(callable(Redis): mixed) $callback
     * @return ($callback is null ? Redis : array<int, mixed>|false)
     */
    public function pipeline(?callable $callback = null): Redis|array|false
    {
        return $this->executeMultiExec('pipeline', $callback);
    }

    /**
     * Execute commands in a transaction.
     *
     * @param null|(callable(Redis): mixed)|(callable(RedisCluster): mixed) $callback
     * @return ($callback is null ? false|Redis|RedisCluster : array<int, mixed>|false)
     */
    public function transaction(?callable $callback = null): Redis|RedisCluster|array|false
    {
        return $this->executeMultiExec('multi', $callback);
    }

    /**
     * Execute multi-exec commands with optional callback.
     *
     * @return ($callback is null
     *     ? ($command is 'pipeline' ? Redis : Redis|RedisCluster|false)
     *     : array<int, mixed>|false)
     */
    private function executeMultiExec(string $command, ?callable $callback = null): Redis|RedisCluster|array|false
    {
        if (is_null($callback)) {
            return $this->__call($command, []);
        }

        $existingConnection = CoroutineContext::get($this->getContextKey());
        $hasExistingConnection = $existingConnection instanceof RedisConnection;
        $mode = $this->queueingMode($existingConnection);
        if ($command === 'multi' && $mode === Redis::PIPELINE) {
            throw new LogicException('Cannot run a transaction callback inside an open Redis pipeline. Queue the transaction with multi() and exec() on the pipeline client.');
        }

        $instance = $this->dispatchCommand($command, [], ownsStart: $mode === Redis::ATOMIC);
        if ($instance === false) {
            $operation = $command === 'multi' ? 'transaction' : 'pipeline';
            throw new RedisException("Failed to start Redis {$operation} on connection [{$this->poolName}].");
        }

        $result = null;
        $operationFailure = null;
        $cleanupFailure = null;

        try {
            // The callback drives the native client, so classify its escaping failures and EXEC's separately.
            swoole_clear_error();
            $callback($instance);
            swoole_clear_error();
            $result = $instance->exec();

            if ($command === 'multi' && $hasExistingConnection) {
                $connection = CoroutineContext::get($this->getContextKey());

                if ($connection instanceof RedisConnection) {
                    $connection->clearWatchState();
                }
            }
        } catch (Throwable $exception) {
            $operationFailure = RedisCancellation::cancellationFrom(
                $exception,
                'Executing the Redis transaction was canceled.',
            ) ?? $exception;
            $connection = CoroutineContext::get($this->getContextKey());

            if ($connection instanceof RedisConnection) {
                $connection->invalidate();
            }
        }

        if (! $hasExistingConnection) {
            try {
                $this->releaseContextConnection();
            } catch (Throwable $exception) {
                $cleanupFailure = $exception;
            }
        }

        RedisCancellation::throwOperationOrCleanupFailure($operationFailure, $cleanupFailure);

        return $result;
    }

    /**
     * Pass dynamic method calls to a pooled Redis connection.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        return $this->dispatchCommand($name, $arguments);
    }

    /**
     * Execute a command and settle ownership of its pooled connection.
     *
     * @param array<array-key, mixed> $arguments
     */
    private function dispatchCommand(string $name, array $arguments, bool $ownsStart = false): mixed
    {
        $command = strtolower($name);

        if (in_array($command, ['subscribe', 'psubscribe'], true)) {
            $this->handleSubscribe($command, $arguments);

            return null;
        }

        if (in_array($command, self::CONNECTION_BOUND_METHODS, true)) {
            throw new BadMethodCallException(sprintf(
                'Redis connection method [%s] must be called on a held Redis connection. Use Redis::withConnection(...) or Redis::withPinnedConnection(...).',
                $name
            ));
        }

        $connection = $this->connectionForOperation(true, $previousTransform);
        $hasContextConnection = $previousTransform !== null;

        $start = hrtime(true) / 1e9;
        $result = null;
        $commandException = null;
        $eventException = null;
        $cleanupException = null;

        try {
            /** @var RedisConnection $connection */
            $connection = $connection->getConnection();
            $result = $command === 'discard'
                ? $connection->discardTransaction()
                : $connection->{$name}(...$arguments);
        } catch (Throwable $throwable) {
            $commandException = $throwable;

            if (! Coroutine::causedByCancellation($commandException)) {
                try {
                    $dispatcher = $connection->getEventDispatcher();

                    if ($dispatcher?->hasListeners(CommandFailed::class)) {
                        $time = round((hrtime(true) / 1e9 - $start) * 1000, 2);
                        $this->dispatchCommandEvent(
                            $dispatcher,
                            new CommandFailed($name, $arguments, $throwable, $connection, $time),
                            $connection,
                            $hasContextConnection,
                        );
                    }
                } catch (Throwable $throwable) {
                    $eventException = $throwable;
                }
            }
        }

        if ($commandException === null) {
            try {
                $dispatcher = $connection->getEventDispatcher();

                if ($dispatcher?->hasListeners(CommandExecuted::class)) {
                    $time = round((hrtime(true) / 1e9 - $start) * 1000, 2);
                    $this->dispatchCommandEvent(
                        $dispatcher,
                        new CommandExecuted($name, $arguments, $time, $connection),
                        $connection,
                        $hasContextConnection,
                    );
                }
            } catch (Throwable $throwable) {
                $eventException = $throwable;
            }
        }

        try {
            $abandonedStart = $ownsStart && $commandException === null && $result !== false && $eventException !== null;
            if ($abandonedStart) {
                // The callback never received the client, so nobody can finish its queued commands.
                $connection->invalidate();
            }

            if ($hasContextConnection) {
                $connection->shouldTransform($previousTransform);
            } elseif ($commandException === null && $result !== false && ! $abandonedStart && $this->shouldUseSameConnection($command)) {
                // On success with same-connection command: store in context for reuse
                CoroutineContext::set($this->getContextKey(), $connection);

                $coroutineId = Coroutine::id();

                if ($coroutineId > 0) {
                    $deferredReleaseOwnerContextKey = $this->getDeferredReleaseOwnerContextKey();

                    if (CoroutineContext::get($deferredReleaseOwnerContextKey) !== $coroutineId) {
                        Coroutine::defer(function (): void {
                            $this->releaseContextConnection();
                        });

                        CoroutineContext::set($deferredReleaseOwnerContextKey, $coroutineId);
                    }
                }
            } else {
                // Release the connection
                $connection->release();
            }
        } catch (Throwable $throwable) {
            $cleanupException = $throwable;
        }

        if ($commandException !== null && Coroutine::causedByCancellation($commandException)) {
            throw $commandException;
        }

        if ($eventException !== null && Coroutine::causedByCancellation($eventException)) {
            throw $eventException;
        }

        if ($cleanupException !== null && Coroutine::causedByCancellation($cleanupException)) {
            throw $cleanupException;
        }

        if ($eventException !== null) {
            throw $eventException;
        }

        if ($commandException !== null) {
            throw $commandException;
        }

        if ($cleanupException !== null) {
            throw $cleanupException;
        }

        return $result;
    }

    /**
     * Dispatch a command event against its owning connection.
     */
    private function dispatchCommandEvent(
        Dispatcher $dispatcher,
        CommandExecuted|CommandFailed $event,
        RedisConnection $connection,
        bool $hasContextConnection,
    ): void {
        if ($hasContextConnection) {
            $dispatcher->dispatch($event);

            return;
        }

        $contextKey = $this->getContextKey();

        // Synchronous listeners reuse the leased wrapper instead of deadlocking on a reentrant pool checkout.
        // Nested commands retain Laravel's event semantics, including recursion from an unconditional same-command listener.
        CoroutineContext::set($contextKey, $connection);

        try {
            $dispatcher->dispatch($event);
        } finally {
            CoroutineContext::forget($contextKey);
        }
    }

    /**
     * Determine if the connection stored in coroutine context is queuing a pipeline or transaction.
     *
     * @internal
     */
    public function isQueueing(): bool
    {
        return $this->queueingMode(CoroutineContext::get($this->getContextKey())) !== Redis::ATOMIC;
    }

    /**
     * Require an immediate Redis reply before issuing commands on this connection.
     *
     * @internal
     */
    public function ensureNotQueueing(): static
    {
        if ($this->isQueueing()) {
            throw new LogicException("This operation needs an immediate Redis reply. Run it outside the pipeline or transaction on connection [{$this->poolName}].");
        }

        return $this;
    }

    /**
     * Get the native mode that the next command on this connection will use.
     */
    private function queueingMode(?RedisConnection $connection): int
    {
        // An invalidated connection reconnects before its next command.
        return $connection !== null && $connection->check()
            ? ($connection->client()?->getMode() ?? Redis::ATOMIC)
            : Redis::ATOMIC;
    }

    /**
     * Release the connection stored in coroutine context.
     *
     * @internal
     */
    public function releaseContextConnection(): void
    {
        $contextKey = $this->getContextKey();
        $connection = CoroutineContext::get($contextKey);

        CoroutineContext::forget($contextKey);

        if ($connection instanceof RedisConnection) {
            $connection->release();
        }
    }

    /**
     * Discard the connection stored in coroutine context.
     *
     * @internal
     */
    public function discardContextConnection(): void
    {
        $contextKey = $this->getContextKey();
        $connection = CoroutineContext::get($contextKey);

        CoroutineContext::forget($contextKey);

        if ($connection instanceof RedisConnection) {
            $connection->discard();
        }
    }

    /**
     * Handle subscribe/psubscribe using the coroutine-native subscriber.
     *
     * Creates a dedicated socket connection (not from the pool) and bridges
     * the channel-based subscriber to the Laravel-style callback API.
     *
     * @param array<array-key, mixed> $arguments
     */
    protected function handleSubscribe(string $name, array $arguments): void
    {
        $channels = Arr::wrap($arguments[0]);
        $callback = $arguments[1];

        // Return idle database sessions before connecting and waiting for the first message.
        ConnectionResolver::releaseIdleConnections();

        $subscriber = $this->subscriber();
        $failure = null;

        try {
            if ($name === 'subscribe') {
                $subscriber->subscribe(...$channels);
            } else {
                $subscriber->psubscribe(...$channels);
            }

            $channel = $subscriber->channel();

            while (true) {
                $message = $channel->pop();

                if ($message === false) {
                    if ($channel->wasCanceled()) {
                        throw new CanceledException('The Redis subscriber message wait was canceled.');
                    }

                    break;
                }

                $callback($message->payload, $message->channel);
                unset($message);

                // The callback may have queried the database before the next wait.
                ConnectionResolver::releaseIdleConnections();
            }
        } catch (Throwable $exception) {
            $failure = $exception;
        } finally {
            if (! $subscriber->closed) {
                try {
                    $subscriber->close();
                } catch (Throwable $exception) {
                    if ($failure === null || ! Coroutine::causedByCancellation($failure)) {
                        // Required close failure is terminal unless cancellation is already primary.
                        $failure = $exception;
                    }
                }
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Determine which commands must reuse the same connection.
     */
    protected function shouldUseSameConnection(string $methodName): bool
    {
        return in_array($methodName, [
            'multi',
            'pipeline',
            'select',
            'watch',
        ], true);
    }

    /**
     * Get a connection from coroutine context, or from redis connection pool.
     *
     * @param bool $hasContextConnection Whether a connection exists in coroutine context
     * @param bool $transform Whether to enable Laravel-style result transformation
     */
    protected function getConnection(bool $hasContextConnection, bool $transform = true): RedisConnection
    {
        $connection = $hasContextConnection
            ? CoroutineContext::get($this->getContextKey())
            : null;

        $connection = $connection
            ?: $this->poolManager->pool($this->poolName)->borrow();

        if (! $connection instanceof RedisConnection) {
            throw new InvalidRedisConnectionException('The connection is not a valid RedisConnection.');
        }

        return $connection->shouldTransform($transform);
    }

    /**
     * Save a pinned connection's transformation mode before a nested operation changes it.
     */
    private function connectionForOperation(bool $transform, ?bool &$previousTransform): RedisConnection
    {
        $pinned = CoroutineContext::get($this->getContextKey());
        $previousTransform = $pinned instanceof RedisConnection ? $pinned->getShouldTransform() : null;

        return $this->getConnection($pinned !== null, $transform);
    }

    /**
     * The key to identify the connection object in coroutine context.
     */
    protected function getContextKey(): string
    {
        return $this->contextKey ??= $this->poolManager->contextKey('connection.' . $this->poolName);
    }

    /**
     * Get the context key for this coroutine's deferred release owner.
     */
    private function getDeferredReleaseOwnerContextKey(): string
    {
        return $this->deferredReleaseOwnerContextKey ??= $this->poolManager->contextKey('deferred_release_owner.' . $this->poolName);
    }

    /**
     * Execute callback with a pinned connection from the pool.
     *
     * Use this for operations requiring multiple commands on the same connection
     * (e.g., evalSha + getLastError, multi-step Lua operations). The connection
     * is automatically returned to the pool after the callback completes.
     *
     * If a connection is already stored in coroutine context (e.g., from an
     * active multi/pipeline), that connection is reused and not released.
     *
     * @template T
     * @param callable(RedisConnection): T $callback
     * @param bool $transform Whether to enable Laravel-style result transformation (default: true)
     * @return T
     */
    public function withConnection(callable $callback, bool $transform = true): mixed
    {
        $connection = $this->connectionForOperation($transform, $previousTransform);
        $result = null;
        $operationFailure = null;
        $cleanupFailure = null;

        try {
            $connection->getConnection();

            // The callback can drive the native client directly, such as a pipeline it executes.
            swoole_clear_error();
            $result = $callback($connection);
        } catch (Throwable $exception) {
            $operationFailure = $this->callbackFailure($connection, $exception, 'Using a Redis connection was canceled.');
        }

        if ($previousTransform !== null) {
            $connection->shouldTransform($previousTransform);
        } else {
            try {
                $connection->release();
            } catch (Throwable $exception) {
                $cleanupFailure = $exception;
            }
        }

        RedisCancellation::throwOperationOrCleanupFailure($operationFailure, $cleanupFailure);

        // @phpstan-ignore return.type (a failed callback is rethrown before the return)
        return $result;
    }

    /**
     * Pin a pool connection in coroutine context for the duration of a callback.
     *
     * All Redis operations inside the callback will reuse the same connection,
     * avoiding multiple pool checkouts. Re-entrant: if a connection is already
     * pinned, the callback runs on it without re-pinning.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withPinnedConnection(callable $callback): mixed
    {
        $contextKey = $this->getContextKey();
        $connection = $this->connectionForOperation(true, $previousTransform);
        $result = null;
        $operationFailure = null;
        $cleanupFailure = null;

        if ($previousTransform === null) {
            CoroutineContext::set($contextKey, $connection);
        }

        try {
            $connection->getConnection();

            swoole_clear_error();
            $result = $callback();
        } catch (Throwable $exception) {
            $operationFailure = $this->callbackFailure($connection, $exception, 'Using a pinned Redis connection was canceled.');
        }

        if ($previousTransform !== null) {
            $connection->shouldTransform($previousTransform);
        } else {
            CoroutineContext::forget($contextKey);

            try {
                $connection->release();
            } catch (Throwable $exception) {
                $cleanupFailure = $exception;
            }
        }

        RedisCancellation::throwOperationOrCleanupFailure($operationFailure, $cleanupFailure);

        // @phpstan-ignore return.type (a failed callback is rethrown before the return)
        return $result;
    }

    /**
     * Keep a native client interrupted inside a callback out of circulation.
     */
    private function callbackFailure(RedisConnection $connection, Throwable $exception, string $message): Throwable
    {
        $failure = RedisCancellation::cancellationFrom($exception, $message) ?? $exception;

        if (Coroutine::causedByCancellation($failure)) {
            $connection->invalidate();
        } elseif ($failure instanceof RedisException || $failure instanceof RedisClusterException || $failure instanceof ErrorException) {
            $connection->invalidate($failure);
        }

        return $failure;
    }

    /**
     * Execute a callback with serialization and compression temporarily disabled.
     *
     * Pins a pool connection and disables phpredis serialization and compression
     * for the duration of the callback, then restores settings and releases.
     *
     * This is needed for rate limiter counters which must be stored as raw
     * integers — phpredis serialization (e.g., igbinary) would corrupt them.
     *
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     * @return TReturn
     */
    public function withoutSerializationOrCompression(callable $callback): mixed
    {
        return $this->withPinnedConnection(function () use ($callback) {
            $contextKey = $this->getContextKey();
            $connection = CoroutineContext::get($contextKey);

            return $connection->withoutSerializationOrCompression($callback);
        });
    }

    /**
     * Create a coroutine-native Redis subscriber.
     *
     * Returns a Subscriber with its own dedicated socket connection (not from
     * the pool). Use for the channel-based pub/sub API:
     *
     *     $sub = Redis::subscriber();
     *     $sub->subscribe('channel');
     *     while ($message = $sub->channel()->pop()) { ... }
     *     $sub->close();
     */
    public function subscriber(): Subscriber
    {
        $pool = $this->poolManager->pool($this->poolName);
        $config = $pool->getConfig();

        if ($config['sentinel']['enabled'] ?? false) {
            [$host, $port] = $this->sentinelFactory->resolveMaster($config);

            return $this->createSubscriber(
                $config,
                $host,
                $port,
                $config['scheme'],
                $config['context'],
            );
        }

        if (! ($config['cluster']['enabled'] ?? false)) {
            return $this->createSubscriber(
                $config,
                $config['host'],
                $config['port'],
                $config['scheme'],
                $config['context'],
            );
        }

        // Reuse the pin to avoid a second checkout; read it directly to preserve
        // the caller's result transformation mode.
        $contextConnection = CoroutineContext::get($this->getContextKey());
        $connection = $contextConnection ?? $pool->borrow();
        $discoveryException = null;
        $releaseException = null;
        $masters = [];

        try {
            if (! $connection instanceof PhpRedisClusterConnection) {
                throw new InvalidRedisConnectionException(
                    'The Redis Cluster pool returned an invalid connection.'
                );
            }

            $connection->getConnection();
            $masters = $connection->masters();
        } catch (Throwable $exception) {
            // Master discovery reads the client's cached topology; only reconnecting waits, and it classifies itself.
            $discoveryException = $exception;
        }

        if ($contextConnection === null) {
            try {
                $connection->release();
            } catch (Throwable $exception) {
                $releaseException = $exception;
            }
        }

        // Preserve discovery failures over ordinary release failures while
        // still allowing cancellation from either boundary to take precedence.
        if ($discoveryException !== null && Coroutine::causedByCancellation($discoveryException)) {
            throw $discoveryException;
        }

        if ($releaseException !== null && Coroutine::causedByCancellation($releaseException)) {
            throw $releaseException;
        }

        if ($discoveryException !== null) {
            throw $discoveryException;
        }

        if ($releaseException !== null) {
            throw $releaseException;
        }

        $failures = [];

        foreach ($masters as $master) {
            if (! is_array($master)
                || ! isset($master[0], $master[1])
                || ! is_string($master[0])
                || $master[0] === ''
                || (! is_int($master[1]) && ! (is_string($master[1]) && ctype_digit($master[1])))) {
                $failures[] = '[invalid master]: invalid endpoint';
                continue;
            }

            try {
                return $this->createSubscriber(
                    $config,
                    $master[0],
                    (int) $master[1],
                    $config['scheme'],
                    $config['context'],
                );
            } catch (Throwable $exception) {
                if (Coroutine::causedByCancellation($exception)) {
                    throw $exception;
                }

                $failures[] = sprintf(
                    '[%s:%d]: %s',
                    $master[0],
                    $master[1],
                    $exception->getMessage(),
                );
            }
        }

        throw new InvalidRedisConnectionException(sprintf(
            'Unable to connect a Redis subscriber to any Cluster master: %s.',
            implode('; ', $failures),
        ));
    }

    /**
     * Create a dedicated subscriber from a resolved endpoint.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $context
     */
    private function createSubscriber(
        #[SensitiveParameter]
        array $config,
        string $host,
        int $port,
        ?string $scheme,
        #[SensitiveParameter]
        array $context,
    ): Subscriber {
        /** @var null|array<int, string>|string $password */
        $password = $config['password'];

        /** @var null|string $username */
        $username = $config['username'];

        return new Subscriber(
            host: $host,
            port: $port,
            password: $password,
            timeout: $config['timeout'],
            prefix: (string) ($config['options']['prefix'] ?? ''),
            username: $username,
            scheme: $scheme,
            context: $context,
        );
    }

    /**
     * Register a Redis command listener with the connection.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent Redis command event.
     */
    #[BootOnly]
    public function listen(Closure $callback): void
    {
        $container = Container::getInstance();

        if ($container->bound('events')) {
            $container->make('events')->listen(CommandExecuted::class, $callback);
        }
    }

    /**
     * Register a Redis command failure listener with the connection.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent Redis failure event.
     */
    #[BootOnly]
    public function listenForFailures(Closure $callback): void
    {
        $container = Container::getInstance();

        if ($container->bound('events')) {
            $container->make('events')->listen(CommandFailed::class, $callback);
        }
    }

    /**
     * Subscribe to a set of given channels for messages.
     */
    public function subscribe(array|string $channels, Closure $callback): void
    {
        $this->__call('subscribe', [$channels, $callback]);
    }

    /**
     * Subscribe to a set of given channels with wildcards.
     */
    public function psubscribe(array|string $channels, Closure $callback): void
    {
        $this->__call('psubscribe', [$channels, $callback]);
    }

    /**
     * Run a command against the Redis database.
     *
     * @throws Throwable
     */
    public function command(string $method, array $parameters = []): mixed
    {
        return $this->__call($method, $parameters);
    }

    /**
     * Throttle a callback for a maximum number of executions over a given duration.
     */
    public function throttle(string $name): DurationLimiterBuilder
    {
        return new DurationLimiterBuilder($this, $name);
    }

    /**
     * Funnel a callback for a maximum number of simultaneous executions.
     */
    public function funnel(string $name): ConcurrencyLimiterBuilder
    {
        return new ConcurrencyLimiterBuilder($this, $name);
    }

    /**
     * Flush (delete) all Redis keys matching a pattern.
     *
     * Use this for standalone/one-off flush operations. It handles the connection
     * lifecycle automatically (get from pool, flush, release). Uses the default
     * connection, or specify one via Redis::connection($name)->flushByPattern().
     *
     * If you already have a raw connection from
     * withConnection(..., transform: false), call
     * $connection->flushByPattern() directly to avoid redundant pool operations.
     *
     * Uses SCAN to iterate keys efficiently and deletes them in batches.
     * Correctly handles OPT_PREFIX to avoid the double-prefixing bug.
     *
     * @param string $pattern The logical key pattern (e.g., "cache:test:*"). OPT_PREFIX is added automatically;
     *                        the pattern is preserved even when it starts with the same bytes as OPT_PREFIX.
     * @return int Number of keys deleted
     *
     * @throws RedisClusterException|RedisException
     */
    public function flushByPattern(string $pattern): int
    {
        return $this->ensureNotQueueing()->withConnection(
            fn (RedisConnection $connection) => $connection->flushByPattern($pattern),
            transform: false
        );
    }
}
