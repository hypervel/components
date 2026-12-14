<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Coroutine\BorrowedResourcesConcurrency;

use Hypervel\Concurrency\ConcurrencyManager;
use Hypervel\Redis\RedisConnection;
use Hypervel\Support\Facades\Redis;

class ConcurrencyEscapes
{
    public function spawns(ConcurrencyManager $concurrency): void
    {
        Redis::withConnection(function (RedisConnection $connection) use ($concurrency): void {
            $concurrency->run(fn () => $connection->get('a'));
            $concurrency->defer(fn () => $connection->get('b'));
        });
    }
}
