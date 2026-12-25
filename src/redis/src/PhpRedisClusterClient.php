<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Redis;
use RedisCluster;
use Throwable;

use function phpversion;
use function swoole_clear_error;
use function version_compare;

/**
 * @internal
 */
class PhpRedisClusterClient extends RedisCluster
{
    // @TODO Remove both overrides when the minimum PhpRedis version reaches 6.4.0.
    // Before 6.4.0RC1, RedisCluster sent ZUNION for ZINTER and vice versa (phpredis/phpredis#2953).

    /**
     * Return the intersection of the sorted sets.
     *
     * @param array<int, string> $keys
     * @param null|array<int, float|int> $weights
     * @param null|array<array-key, mixed> $options
     * @return array<array-key, mixed>|false|RedisCluster
     */
    public function zinter(array $keys, ?array $weights = null, ?array $options = null): RedisCluster|array|false
    {
        // @phpstan-ignore argument.type (a native client requires the extension)
        return version_compare(phpversion('redis'), '6.4.0RC1', '<')
            ? parent::zunion($keys, $weights, $options ?? [])
            : parent::zinter($keys, $weights, $options ?? []);
    }

    /**
     * Return the union of the sorted sets.
     *
     * @param array<int, string> $keys
     * @param null|array<int, float|int> $weights
     * @param null|array<array-key, mixed> $options
     * @return array<array-key, mixed>|false|RedisCluster
     */
    public function zunion(array $keys, ?array $weights = null, ?array $options = null): RedisCluster|array|false
    {
        // @phpstan-ignore argument.type (a native client requires the extension)
        return version_compare(phpversion('redis'), '6.4.0RC1', '<')
            ? parent::zinter($keys, $weights, $options ?? [])
            : parent::zunion($keys, $weights, $options ?? []);
    }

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

        // @TODO Remove once the minimum PhpRedis closes on both refused EXEC and partial replies (#2961).
        swoole_clear_error();

        try {
            $result = parent::exec();
        } catch (Throwable $exception) {
            return RedisCancellation::closeAfterFailedExec($this, $exception);
        }

        return $result === false ? RedisCancellation::closeAfterFailedExec($this) : $result;
    }
}
