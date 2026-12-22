<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use RedisCluster;
use RedisClusterException;

/**
 * @internal
 */
class PhpRedisClusterClient extends RedisCluster
{
    /**
     * Execute the queued commands.
     *
     * @return array<int, mixed>|false
     */
    public function exec(): array|false
    {
        try {
            return parent::exec();
        } catch (RedisClusterException $exception) {
            // A refused or timed-out EXEC can leave replies for the next caller.
            // @TODO Remove once the minimum PhpRedis includes 7ad2f798 and both cases pass without this override.
            $this->close();

            throw $exception;
        }
    }
}
