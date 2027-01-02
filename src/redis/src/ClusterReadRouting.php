<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use InvalidArgumentException;
use RedisCluster;

enum ClusterReadRouting: string
{
    case Primary = 'primary';
    case ReplicaOnError = 'replica_on_error';
    case PrimaryAndReplicas = 'primary_and_replicas';
    case Replicas = 'replicas';

    /** @internal */
    public function requirePrimary(string $connection, string $feature): void
    {
        if ($this !== self::Primary) {
            throw new InvalidArgumentException("{$feature} requires primary reads. Set options.read_routing to primary on Redis connection [{$connection}].");
        }
    }

    /** @internal */
    public function nativeValue(): int
    {
        return match ($this) {
            self::Primary => RedisCluster::FAILOVER_NONE,
            self::ReplicaOnError => RedisCluster::FAILOVER_ERROR,
            self::PrimaryAndReplicas => RedisCluster::FAILOVER_DISTRIBUTE,
            self::Replicas => RedisCluster::FAILOVER_DISTRIBUTE_SLAVES,
        };
    }
}
