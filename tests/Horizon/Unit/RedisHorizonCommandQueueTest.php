<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Unit;

use Hypervel\Horizon\RedisHorizonCommandQueue;
use Hypervel\Tests\Horizon\UnitTestCase;
use RedisException;

class RedisHorizonCommandQueueTest extends UnitTestCase
{
    public function testRefusedPushDoesNotReportSuccess(): void
    {
        [$connection, $client] = $this->redisConnection(cluster: true);
        $client->expects('rPush')->returns(false);
        $client->allows('getLastError')->returns(null);
        $queue = new RedisHorizonCommandQueue($this->redisFactory($connection));

        $this->expectException(RedisException::class);
        $queue->push('master', 'pause');
    }

    public function testRefusedLengthReadDoesNotPopCommands(): void
    {
        [$connection, $client] = $this->redisConnection(cluster: true);
        $client->expects('lLen')->returns(false);
        $client->allows('getLastError')->returns(null);
        $queue = new RedisHorizonCommandQueue($this->redisFactory($connection));

        $this->expectException(RedisException::class);
        $queue->pending('master');
    }

    public function testRefusedPopDoesNotReportAnEmptyQueue(): void
    {
        [$connection, $client] = $this->redisConnection(cluster: true);
        $client->expects('lLen')->returns(1);
        $client->expects('lPop')->with('commands:master', 1)->returns(false);
        $client->allows('getLastError')->returns(null);
        $queue = new RedisHorizonCommandQueue($this->redisFactory($connection));

        $this->expectException(RedisException::class);
        $queue->pending('master');
    }
}
