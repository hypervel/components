<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Redis;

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
        $pipeline = $this->getMode() === self::PIPELINE;
        $result = false;

        try {
            return $result = parent::exec();
        } finally {
            // A refused MULTI block can leave unread pipeline replies. A WATCH conflict outside a pipeline is safe.
            // @TODO Remove this override once the minimum PhpRedis includes phpredis/phpredis#3027.
            if ($pipeline && $result === false && $this->isConnected()) {
                $this->close();
            }
        }
    }
}
