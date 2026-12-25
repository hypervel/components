<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations;

use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;

/**
 * Increment the value of an item in the cache.
 */
class Increment
{
    /**
     * Create a new increment operation instance.
     */
    public function __construct(
        private readonly StoreContext $context,
    ) {
    }

    /**
     * Execute the increment operation.
     */
    public function execute(string $key, int $value = 1): int|false
    {
        // @phpstan-ignore return.type (the store requires an immediate, untransformed reply)
        return $this->context->withConnection(function (RedisConnection $connection) use ($key, $value) {
            return $connection->incrBy($this->context->prefix() . $key, $value);
        });
    }
}
