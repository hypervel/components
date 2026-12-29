<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Redis\Operations;

use Hypervel\Tests\Cache\Redis\RedisCacheTestCase;
use RedisException;

class FlushTest extends RedisCacheTestCase
{
    public function testFlushOnlyUnlinksValuesAndTagMetadataOnTheRawConnection(): void
    {
        $connection = $this->mockConnection();
        $connection->client()->expects('scan')->returns(['prefix:foo', 'prefix:_lock:foo', 'prefix:_any:tag:registry']);
        $connection->client()->expects('unlink')->with('prefix:foo', 'prefix:_any:tag:registry')->returns(2);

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
