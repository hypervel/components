<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Redis;
use RedisCluster;
use RedisException;
use Throwable;

use function str_starts_with;
use function swoole_clear_error;

/**
 * @internal
 */
class PhpRedisClient extends Redis
{
    /**
     * Determine whether Redis refused a new connection.
     *
     * @phpstan-assert-if-true !=null $error
     */
    public static function isClientLimitError(?string $error): bool
    {
        // @TODO Remove once the minimum PhpRedis throws for maxclients on both standalone and Cluster connections.
        return $error !== null && str_starts_with($error, 'ERR max number of clients');
    }

    /**
     * Distinguish a refused connection from an empty command result.
     */
    public static function throwIfClientLimitReached(Redis|RedisCluster $client, ?string $error): void
    {
        if (self::isClientLimitError($error)) {
            // PhpRedis retains the error even after reconnecting successfully.
            $client->clearLastError();

            throw new RedisException($error);
        }
    }

    /**
     * Execute the queued commands.
     *
     * @return array<int, mixed>|false|Redis
     */
    public function exec(): Redis|array|false
    {
        // @TODO Remove once PhpRedis drains replies after a refused pipelined MULTI (#3027)
        // and reports cancellation and client limits instead of returning false.
        $mode = $this->getMode();
        swoole_clear_error();

        try {
            $result = parent::exec();

            // A refusal supplies one reply. Reading a second reply on the closed socket already throws.
            if ($mode === self::PIPELINE && $result === [false]) {
                self::throwIfClientLimitReached($this, $this->getLastError());
            }
        } catch (Throwable $exception) {
            return RedisCancellation::closeAfterFailedExec($this, $exception);
        }

        // A WATCH conflict returns false but leaves the standalone connection healthy.
        if ($result === false && ($mode === self::PIPELINE || RedisCancellation::socketWasCanceled())) {
            return RedisCancellation::closeAfterFailedExec($this);
        }

        return $result;
    }
}
