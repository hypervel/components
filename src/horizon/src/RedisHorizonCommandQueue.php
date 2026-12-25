<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use Hypervel\Contracts\Redis\Factory as Redis;
use Hypervel\Horizon\Contracts\HorizonCommandQueue;
use Hypervel\Redis\RedisProxy;
use RedisException;

use function is_array;
use function is_int;
use function json_decode;
use function json_encode;

class RedisHorizonCommandQueue implements HorizonCommandQueue
{
    /**
     * Create a new command queue instance.
     */
    public function __construct(
        public Redis $redis
    ) {
    }

    /**
     * Push a command onto a given queue.
     */
    public function push(string $name, string $command, array $options = []): void
    {
        $result = $this->connection()->rPush('commands:' . $name, json_encode([
            'command' => $command,
            'options' => $options,
        ]));

        if ($result === false) {
            throw new RedisException('Redis RPUSH failed.');
        }
    }

    /**
     * Get the pending commands for a given queue name.
     */
    public function pending(string $name): array
    {
        $connection = $this->connection()->ensureNotQueueing();
        $key = 'commands:' . $name;
        $length = $connection->lLen($key);

        if ($length === 0) {
            return [];
        }

        if (! is_int($length)) {
            throw new RedisException('Redis LLEN failed.');
        }

        // Read and remove commands together so a failed read cannot discard them.
        $pending = $connection->lPop($key, $length) ?? [];
        if (! is_array($pending)) {
            throw new RedisException('Redis LPOP failed.');
        }

        $commands = [];
        foreach ($pending as $command) {
            $commands[] = (object) json_decode($command, true);
        }

        return $commands;
    }

    /**
     * Flush the command queue for a given queue name.
     */
    public function flush(string $name): void
    {
        $this->connection()->del('commands:' . $name);
    }

    /**
     * Get the Redis connection instance.
     */
    protected function connection(): RedisProxy
    {
        return $this->redis->connection('horizon');
    }
}
