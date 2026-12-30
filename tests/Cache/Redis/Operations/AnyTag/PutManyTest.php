<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Redis\Operations\AnyTag;

use Hypervel\Tests\Cache\Redis\RedisCacheTestCase;
use JMac\Testing\Matching\Argument;

use function array_slice;
use function serialize;
use function time;

/**
 * Tests for the PutMany operation (union tags).
 */
class PutManyTest extends RedisCacheTestCase
{
    public function testPutManyWithTagsStoresMultipleItems(): void
    {
        $connection = $this->mockConnection();

        $connection->expects('evalWithShaCache')
            ->with(
                Argument::type('string'),
                ['prefix:0', 'prefix:01', 'prefix:0:_any:tags', 'prefix:01:_any:tags'],
                Argument::capture($args),
            )
            ->returns(1);

        $store = $this->createStore($connection, tagMode: 'any');
        $this->assertTrue($store->anyTagOps()->putMany()->execute(['0' => 'bar', '01' => 'qux'], 60, ['users', 'users']));
        $this->assertSame(['0', '01', serialize('bar'), serialize('qux'), 'users'], array_slice($args, 5));
    }

    public function testPutManyUsesOneBatchedHsetexPerTagInClusterMode(): void
    {
        [$redis, $client] = $this->createClusterStore(tagMode: 'any');

        $client->expects('smembers')->times(2)->returns([]);
        $client->expects('setex')->times(2)->returns(true);
        $client->expects('multi')->times(2)->returns($client);
        $client->expects('del')->times(2)->returns($client);
        $client->expects('sadd')->times(2)->returns($client);
        $client->expects('expire')->times(2)->returns($client);
        $client->expects('exec')->times(2)->returns([]);
        $client->expects('hsetex')
            ->with(
                'prefix:_any:tag:users:entries',
                ['foo' => '1', 'baz' => '1'],
                ['EX' => 60],
            )
            ->returns(2);
        $client->expects('hSet')->never();
        $client->expects('hexpire')->never();
        $client->expects('zadd')->returns(1);

        $result = $redis->anyTagOps()->putMany()->execute([
            'foo' => 'bar',
            'baz' => 'qux',
        ], 60, ['users']);

        $this->assertTrue($result);
    }

    public function testClusterOnlyReplacesTagsForKeysThatWereWritten(): void
    {
        [$store, $client] = $this->createClusterStore(tagMode: 'any');
        $client->expects('smembers')->times(2)->returns(['old']);
        $client->expects('setex')->times(2)->returns(false, true);
        $client->expects('multi')->returns($client);
        $client->expects('del')->with('prefix:12:_any:tags')->returns($client);
        $client->expects('sadd')->returns($client);
        $client->expects('expire')->returns($client);
        $client->expects('exec')->returns([1, 1, true]);
        $client->expects('hdel')->with('prefix:_any:tag:old:entries', '12')->returns(1);
        $client->expects('hsetex')->with('prefix:_any:tag:users:entries', [12 => '1'], ['EX' => 60])->returns(1);
        $client->expects('zadd')->returns(0);

        $this->assertFalse($store->tags(['users'])->tryPutMany(['bad' => 'first', 12 => 'second'], 60));
    }

    public function testPutManyNormalizesExpiringMetadata(): void
    {
        $connection = $this->mockConnection();
        $startedAt = time();

        $connection->expects('evalWithShaCache')
            ->with(Argument::type('string'), Argument::any(), Argument::capture($args))
            ->returns(0);

        $store = $this->createStore($connection, tagMode: 'any');
        $this->assertFalse($store->anyTagOps()->putMany()->execute(['foo' => 'bar'], -60, ['users']));
        $this->assertSame(1, $args[0]);
        $this->assertGreaterThan($startedAt, $args[4]);
    }

    public function testClusterReadsAllReverseIndexesBeforeWritingTheChunk(): void
    {
        [$store, $client] = $this->createClusterStore(tagMode: 'any');
        $client->expects('smembers')->with('prefix:12:_any:tags')->returns([]);
        $client->expects('smembers')->with('prefix:bad:_any:tags')->returns(false);
        $client->expects('setex')->never();

        $this->assertFalse($store->tags(['users'])->tryPutMany(['12' => 'first', 'bad' => 'second'], 60));
    }
}
