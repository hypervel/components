<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Redis;

interface ReportsRedisUsage
{
    /**
     * Report this provider's configured Redis dependencies without connecting.
     */
    public function reportRedisUsage(RedisUsage $usage): void;
}
