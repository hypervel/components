<?php

declare(strict_types=1);

namespace Hypervel\Redis\Operations;

use Closure;
use Hypervel\Redis\RedisConnection;
use RedisClusterException;
use RedisException;

use function count;
use function is_int;

/**
 * Match logical keys on a raw connection. Partial clears bypass cache tag maintenance.
 */
final class FlushByPattern
{
    /**
     * Number of keys to buffer before executing a batch delete.
     * Balances memory usage vs. number of Redis round-trips.
     */
    private const int BUFFER_SIZE = 1000;

    /**
     * Create a new pattern flush instance.
     *
     * @param RedisConnection $connection A held raw Redis connection (not released until done)
     */
    public function __construct(
        private readonly RedisConnection $connection,
    ) {
    }

    /**
     * Execute the pattern flush operation.
     *
     * @param string $pattern The logical key pattern (e.g., "cache:test:*"). OPT_PREFIX is added automatically;
     *                        the pattern is preserved even when it starts with the same bytes as OPT_PREFIX.
     * @param null|Closure(string): bool $shouldDelete receives a key without the client prefix
     * @return int Number of keys deleted
     *
     * @throws RedisClusterException|RedisException
     */
    public function execute(string $pattern, ?Closure $shouldDelete = null): int
    {
        $deletedCount = 0;
        $buffer = [];

        foreach ($this->connection->safeScan($pattern) as $key) {
            if ($shouldDelete !== null && ! $shouldDelete($key)) {
                continue;
            }

            $buffer[] = $key;

            if (count($buffer) >= self::BUFFER_SIZE) {
                $deletedCount += $this->deleteKeys($buffer);
                $buffer = [];
            }
        }

        if (! empty($buffer)) {
            $deletedCount += $this->deleteKeys($buffer);
        }

        return $deletedCount;
    }

    /**
     * Delete a batch of keys.
     *
     * @param array<string> $keys Keys to delete (without OPT_PREFIX - phpredis adds it)
     * @return int Number of keys deleted
     *
     * @throws RedisClusterException|RedisException
     */
    private function deleteKeys(array $keys): int
    {
        $this->connection->clearLastError();
        $result = $this->connection->unlink(...$keys);

        if (is_int($result)) {
            return $result;
        }

        throw new RedisException(
            $this->connection->getLastError()
                ?? 'Redis UNLINK failed while deleting keys by pattern.',
        );
    }
}
