<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations;

use Hypervel\Cache\Redis\Support\Serialization;
use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;

class Add
{
    /**
     * Create a new add operation instance.
     */
    public function __construct(
        private readonly StoreContext $context,
        private readonly Serialization $serialization,
    ) {
    }

    /** @param null|positive-int $seconds */
    public function execute(string $key, mixed $value, ?int $seconds): bool
    {
        return $this->context->withConnection(function (RedisConnection $connection) use ($key, $value, $seconds) {
            return (bool) $connection->set(
                $this->context->prefix() . $key,
                $this->serialization->serialize($connection, $value),
                $seconds === null ? ['NX'] : ['EX' => $seconds, 'NX']
            );
        });
    }
}
