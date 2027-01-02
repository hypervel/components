<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Support;

use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisProxy;
use LogicException;
use Redis;
use RedisException;
use Throwable;

use function is_array;

final readonly class StoreContext
{
    public function __construct(
        private RedisFactory $redis,
        private string $connectionName,
        private string $prefix,
        private bool $replica = false,
    ) {
    }

    public function connectionName(): string
    {
        return $this->connectionName;
    }

    /**
     * Get the cache key prefix.
     */
    public function prefix(): string
    {
        return $this->prefix;
    }

    /**
     * Prefix the keys for a multi-key read in their original order.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    public function prefixedKeys(array $keys): array
    {
        $prefix = $this->prefix();

        if ($prefix === '') {
            return $keys;
        }

        $prefixed = [];

        foreach ($keys as $key) {
            $prefixed[] = $prefix . $key;
        }

        return $prefixed;
    }

    /**
     * Fetch the raw MGET reply and the serializer mode used for the entire batch.
     *
     * @param list<string> $keys
     * @return array{array<int, mixed>, bool}
     *
     * @throws RedisException
     */
    public function readMany(array $keys): array
    {
        $prefixedKeys = $this->prefixedKeys($keys);

        return $this->withConnection(fn (RedisConnection $connection): array => [
            $this->mget($connection, $prefixedKeys),
            $connection->serialized(),
        ]);
    }

    /**
     * Run MGET on the given connection and throw when Redis reports a command error.
     *
     * @param list<string> $prefixedKeys
     * @return array<int, mixed>
     *
     * @throws RedisException
     */
    public function mget(RedisConnection $connection, array $prefixedKeys): array
    {
        $values = $connection->mget($prefixedKeys);

        if (! is_array($values)) {
            throw new RedisException($connection->getLastError() ?: 'Redis MGET failed.');
        }

        return $values;
    }

    /**
     * Execute callback with a held connection from the pool.
     *
     * Delegates to Redis::withConnection(), so a connection held in coroutine context
     * is reused. Cache operations use raw phpredis behavior unless they explicitly
     * request response transformations.
     *
     * @template T
     * @param callable(RedisConnection): T $callback
     * @return T
     */
    public function withConnection(callable $callback, bool $transform = false): mixed
    {
        $redis = $this->redis->connection($this->connectionName);

        if (! $this->replica) {
            $redis->ensurePrimaryReads('Cache');
        }

        self::ensureNotQueuing($redis);

        return $redis->withConnection($callback, transform: $transform);
    }

    /**
     * Run write commands in one pipeline.
     *
     * @param callable(Redis): void $commands
     * @return false|list<mixed>
     */
    public function pipeline(RedisConnection $connection, callable $commands): array|false
    {
        try {
            $pipeline = $connection->pipeline();
            $commands($pipeline);

            return $pipeline->exec();
        } catch (Throwable $exception) {
            // A failed pipeline can leave queued commands or unread replies on a connection a caller may still hold.
            $connection->invalidate();

            throw $exception;
        }
    }

    /**
     * Ensure a cache operation does not run on a connection queuing a caller's pipeline or transaction.
     *
     * Commands queued there return no replies until the caller's EXEC, so reads, results
     * and lock acquisition would be wrong while their writes still ran later.
     *
     * @internal
     *
     * @throws LogicException
     */
    public static function ensureNotQueuing(RedisProxy $redis): void
    {
        if ($redis->isQueueing()) {
            throw new LogicException(
                'Redis cache operations cannot run while their connection is queuing a pipeline or transaction. Run them before or after it.'
            );
        }
    }

    /**
     * Check if the connection is a Redis Cluster.
     */
    public function isCluster(): bool
    {
        return $this->redis
            ->connection($this->connectionName)
            ->isCluster();
    }
}
