<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Redis\Operations;

use Hypervel\Tests\Cache\Redis\RedisCacheTestCase;
use RedisException;

class FlushTest extends RedisCacheTestCase
{
    public function testPlainFlushPreservesLocksAndIndexedEntries(): void
    {
        $connection = $this->mockConnection();
        $connection->client()->expects('scan')->returns(['prefix:foo', 'prefix:_lock:foo', 'prefix:_tagged:registry', 'prefix:_tagged:d:foo']);
        $connection->client()->expects('unlink')->with('prefix:foo')->returns(1);

        $this->assertTrue($this->createStore($connection)->flush());
    }

    public function testFlushPropagatesFailedDeletion(): void
    {
        $connection = $this->mockConnection();
        $connection->client()->expects('scan')->returns(['prefix:foo']);
        $connection->client()->expects('unlink')->with('prefix:foo')->returns(false);

        $this->expectException(RedisException::class);
        $this->expectExceptionMessageIsOrContains('UNLINK');

        $this->createStore($connection)->flush();
    }
}
