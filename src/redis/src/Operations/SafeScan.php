<?php

declare(strict_types=1);

namespace Hypervel\Redis\Operations;

use Generator;
use Hypervel\Redis\Exceptions\InvalidRedisConnectionException;
use Hypervel\Redis\PhpRedisClusterConnection;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisPattern;
use LogicException;
use Redis;
use RedisException;

use function is_array;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Scan physical keys and return logical keys that PhpRedis can prefix again.
 */
final class SafeScan
{
    /**
     * Create a new safe scan instance.
     *
     * @param RedisConnection $connection The Redis connection (with transform: false for raw phpredis semantics)
     * @param string $optPrefix The OPT_PREFIX value (from $connection->getOption(Redis::OPT_PREFIX))
     */
    public function __construct(
        private readonly RedisConnection $connection,
        private readonly string $optPrefix,
    ) {
        if ($connection->getShouldTransform()) {
            throw new InvalidRedisConnectionException(
                'SafeScan requires a raw Redis connection. Use withConnection(..., transform: false).'
            );
        }
    }

    /**
     * Execute the scan operation.
     *
     * @param string $pattern The logical key pattern (e.g., "cache:users:*"). OPT_PREFIX is added automatically;
     *                        the pattern is preserved even when it starts with the same bytes as OPT_PREFIX.
     * @param int $count The COUNT hint for SCAN (not a limit, just a hint to Redis)
     * @return Generator<string> yields keys with OPT_PREFIX stripped, safe for use with
     *                           other phpredis commands that auto-add the prefix
     */
    public function execute(string $pattern, int $count = 1000): Generator
    {
        $this->ensureNotQueueing();
        $prefixLength = strlen($this->optPrefix);
        $scanPattern = RedisPattern::escape($this->optPrefix) . $pattern;
        $nodes = $this->connection instanceof PhpRedisClusterConnection
            ? $this->connection->masters()
            : [null];

        foreach ($nodes as $node) {
            $iterator = null;
            $scan = function () use (&$iterator, $node, $scanPattern, $count): mixed {
                return $node === null
                    ? $this->connection->scan($iterator, $scanPattern, $count)
                    : $this->connection->scan($iterator, $node, $scanPattern, $count);
            };

            do {
                $this->ensureNotQueueing();
                if ($node === null) {
                    $this->connection->clearLastError();
                }

                // PhpRedis would prepend the unescaped prefix. Restore its options before yielding.
                $keys = $this->connection->withoutScanPrefix($scan);

                if (! is_array($keys)) {
                    throw new RedisException($this->connection->getLastError() ?? 'Redis SCAN failed.');
                }

                foreach ($keys as $key) {
                    yield $prefixLength > 0 && str_starts_with($key, $this->optPrefix)
                        ? substr($key, $prefixLength)
                        : $key;
                }
            } while ($iterator > 0);
        }
    }

    /**
     * Check again on each page because the caller may queue commands between yields.
     */
    private function ensureNotQueueing(): void
    {
        if (($this->connection->client()?->getMode() ?? Redis::ATOMIC) !== Redis::ATOMIC) {
            throw new LogicException('Redis scans require immediate replies. Finish the pipeline or transaction before scanning.');
        }
    }
}
