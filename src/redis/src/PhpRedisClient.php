<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Redis;
use Throwable;

use function swoole_clear_error;

/**
 * @internal
 */
class PhpRedisClient extends Redis
{
    /**
     * Execute the queued commands.
     *
     * @return array<int, mixed>|false|Redis
     */
    public function exec(): Redis|array|false
    {
        // @TODO Remove once the minimum PhpRedis drains refused pipelines (#3027) and closes on partial replies (#2961).
        $mode = $this->getMode();
        swoole_clear_error();

        try {
            $result = parent::exec();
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
