<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations;

use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;

/**
 * Decrement the value of an item in the cache.
 */
class Decrement
{
    /**
     * Create a new decrement operation instance.
     */
    public function __construct(
        private readonly StoreContext $context,
    ) {
    }

    /**
     * Execute the decrement operation.
     */
    public function execute(string $key, int $value = 1): int|false
    {
        // @phpstan-ignore return.type (the store requires an immediate, untransformed reply)
        return $this->context->withConnection(function (RedisConnection $connection) use ($key, $value) {
            return $connection->decrBy($this->context->prefix() . $key, $value);
        });
    }
}
