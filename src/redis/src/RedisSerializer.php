<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Hypervel\Redis\Exceptions\InvalidRedisOptionException;
use Redis;

use function constant;
use function defined;
use function strtoupper;

enum RedisSerializer: string
{
    case None = 'none';
    case Php = 'php';
    case Igbinary = 'igbinary';
    case MsgPack = 'msgpack';
    case Json = 'json';

    /** @internal */
    public function nativeValue(): int
    {
        $constant = Redis::class . '::SERIALIZER_' . strtoupper($this->value);
        if (! defined($constant)) {
            throw new InvalidRedisOptionException("Install PhpRedis with {$this->value} serialization support.");
        }

        return constant($constant);
    }
}
