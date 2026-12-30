<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use RedisCluster;

enum ClusterFailover: string
{
    case None = 'none';
    case Error = 'error';
    case Distribute = 'distribute';
    case DistributeReplicas = 'distribute_replicas';

    /** @internal */
    public function nativeValue(): int
    {
        return match ($this) {
            self::None => RedisCluster::FAILOVER_NONE,
            self::Error => RedisCluster::FAILOVER_ERROR,
            self::Distribute => RedisCluster::FAILOVER_DISTRIBUTE,
            self::DistributeReplicas => RedisCluster::FAILOVER_DISTRIBUTE_SLAVES,
        };
    }
}
