<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Hypervel\Redis\Exceptions\InvalidRedisOptionException;
use Redis;

use function constant;
use function defined;
use function strtoupper;

enum RedisCompression: string
{
    case None = 'none';
    case Lzf = 'lzf';
    case Zstd = 'zstd';
    case Lz4 = 'lz4';

    /** @internal */
    public function nativeValue(): int
    {
        $constant = Redis::class . '::COMPRESSION_' . strtoupper($this->value);
        if (! defined($constant)) {
            throw new InvalidRedisOptionException("Install PhpRedis with {$this->value} compression support.");
        }

        return constant($constant);
    }
}
