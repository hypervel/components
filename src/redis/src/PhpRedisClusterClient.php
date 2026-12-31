<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Redis;
use RedisCluster;
use Throwable;

use function swoole_clear_error;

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
        if ($this->getMode() !== Redis::MULTI) {
            return parent::exec();
        }

        // @TODO Remove once PhpRedis drains all nodes after a failed EXEC (#3086)
        // and reports cancellation instead of returning false.
        swoole_clear_error();

        try {
            $result = parent::exec();
        } catch (Throwable $exception) {
            return RedisCancellation::closeAfterFailedExec($this, $exception);
        }

        return $result === false ? RedisCancellation::closeAfterFailedExec($this) : $result;
    }
}
