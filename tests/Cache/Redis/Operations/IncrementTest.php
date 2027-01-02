<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Redis\Operations;

use Hypervel\Tests\Cache\Redis\RedisCacheTestCase;
use PHPUnit\Framework\Attributes\TestWith;

class IncrementTest extends RedisCacheTestCase
{
    #[TestWith([5, 6])]
    #[TestWith([-5, 4])]
    #[TestWith([1000000, 1000005])]
    #[TestWith([1, false])]
    #[TestWith([-1, false])]
    public function testSignedIncrementPreservesTheRedisReply(int $amount, int|false $reply): void
    {
        $connection = $this->mockConnection();
        $connection->client()->expects('incrby')->with('prefix:foo', $amount)->returns($reply);

        $this->assertSame($reply, $this->createStore($connection)->increment('foo', $amount));
    }

    public function testMissingCountersStartAtZero(): void
    {
        $connection = $this->mockConnection();
        $connection->client()->expects('incrby')->with('prefix:counter', 1)->returns(1);
        $connection->client()->expects('incrby')->with('prefix:negative', -1)->returns(-1);

        $redis = $this->createStore($connection);
        $this->assertSame(1, $redis->increment('counter'));
        $this->assertSame(-1, $redis->increment('negative', -1));
    }
}
