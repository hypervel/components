<?php

declare(strict_types=1);

$seeds = $argv[1] ?? throw new InvalidArgumentException('Provide the Redis Cluster seeds.');
$redis = new RedisCluster(null, explode(',', $seeds), 2, 2);

if (count($redis->_masters()) !== 3) {
    throw new RuntimeException('Redis Cluster did not expose all three masters.');
}

// These tags place one key in each of the three allocated slot ranges.
$keys = ['{cluster-ci-a}:ready', '{cluster-ci-c}:ready', '{cluster-ci-d}:ready'];

try {
    foreach ($keys as $key) {
        if (! $redis->set($key, $key) || $redis->get($key) !== $key) {
            throw new RuntimeException('Redis Cluster keyed routing failed.');
        }
    }
} finally {
    $redis->del(...$keys);
}
