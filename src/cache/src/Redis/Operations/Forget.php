<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations;

use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;
use Redis;

use function array_fill;
use function array_map;
use function count;
use function is_array;

/**
 * Remove an item from the cache.
 */
class Forget
{
    /**
     * Create a new forget operation instance.
     */
    public function __construct(
        private readonly StoreContext $context,
    ) {
    }

    /**
     * Execute the forget (delete) operation.
     */
    public function execute(string $key): bool
    {
        return $this->context->withConnection(function (RedisConnection $connection) use ($key) {
            return $connection->del($this->context->prefix() . $key) !== false;
        });
    }

    /**
     * Remove multiple items from the cache in one pipeline.
     *
     * @param list<string> $keys
     * @return list<bool>
     */
    public function executeMany(array $keys): array
    {
        return $this->context->withConnection(function (RedisConnection $connection) use ($keys): array {
            $prefix = $this->context->prefix();

            // Replaying DEL after a lost connection could remove a value written in the meantime.
            $results = $this->context->pipeline($connection, function (Redis $pipeline) use ($keys, $prefix): void {
                foreach ($keys as $key) {
                    $pipeline->del($prefix . $key);
                }
            });

            return is_array($results)
                ? array_map(static fn ($result): bool => $result !== false, $results)
                : array_fill(0, count($keys), false);
        });
    }
}
