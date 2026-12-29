<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Redis;

use Hypervel\Doctor\Support\RedisUsage;

interface ReportsRedisUsage
{
    /**
     * Report this provider's configured Redis dependencies without connecting.
     */
    public function reportRedisUsage(RedisUsage $usage): void;
}
