<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Redis;

use __PHP_Incomplete_Class;
use Hypervel\Cache\RedisLock;
use Hypervel\Cache\RedisStore;
use Hypervel\Cache\SerializableClassPolicy;
use Hypervel\Contracts\Redis\Factory as Redis;
use Hypervel\Redis\RedisProxy;
use JMac\Testing\Double;
use stdClass;

use function serialize;

class RedisStoreTest extends RedisCacheTestCase
{
    public function testSerializableClassesControlRedisValues(): void
    {
        $denyingConnection = $this->mockConnection();
        $denyingConnection->client()->expects('get')
            ->with('prefix:object')
            ->returns(serialize(new stdClass));
        $allowingConnection = $this->mockConnection();
        $allowingConnection->client()->expects('get')
            ->with('prefix:object')
            ->returns(serialize(new stdClass));

        $denyingStore = new RedisStore(
            $this->createRedisFactory($denyingConnection),
            'prefix:',
            'default',
            false,
        );
        $allowingStore = new RedisStore(
            $this->createRedisFactory($allowingConnection),
            'prefix:',
            'default',
            serializableClasses: [stdClass::class],
        );

        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $denyingStore->get('object'));
        $this->assertInstanceOf(stdClass::class, $allowingStore->get('object'));
    }

    public function testSerializableClassPolicyControlsRedisValues(): void
    {
        $connection = $this->mockConnection();
        $connection->client()->expects('get')
            ->with('prefix:object')
            ->returns(serialize(new stdClass));
        $store = new RedisStore(
            $this->createRedisFactory($connection),
            'prefix:',
            'default',
            serializableClassPolicy: new SerializableClassPolicy(static fn (): false => false),
        );

        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $store->get('object'));
    }

    public function testCounterFailuresAreReturnedWithoutCoercion(): void
    {
        $connection = $this->mockConnection();
        $connection->client()->expects('incrby')->with('prefix:increment', 2)->returns(false);
        $connection->client()->expects('incrby')->with('prefix:negative', -3)->returns(false);
        $redis = $this->createStore($connection);

        $this->assertFalse($redis->increment('increment', 2));
        $this->assertFalse($redis->increment('negative', -3));
    }

    public function testConfiguredStoresKeepIndependentConnectionsAndPrefixes(): void
    {
        $first = $this->mockConnection();
        $first->client()->expects('get')->with('prefix:key')->times(2)->returns(serialize('first'));
        $second = $this->mockConnection();
        $second->client()->expects('get')->with('other:key')->returns(serialize('second'));

        $one = $this->createStore($first, 'prefix:', 'one');
        $two = $this->createStore($second, 'other:', 'two');

        $this->assertSame('first', $one->get('key'));
        $this->assertSame('second', $two->get('key'));
        $this->assertSame('first', $one->get('key'));
    }

    public function testPlainTouchUsesExpire(): void
    {
        $connection = $this->mockConnection();
        $connection->client()->expects('expire')
            ->with('prefix:key', 60)
            ->returns(true);

        $redis = $this->createStore($connection);

        $this->assertTrue($redis->touch('key', 60));
    }

    public function testIndexedTouchStopsIfTheMembershipChangedDuringRefresh(): void
    {
        $connection = $this->mockConnection();
        $connection->expects('evalWithShaCache')->times(2)->returns(['users'], 0);

        $this->assertFalse($this->createStore($connection, tags: true)->touch('key', 60));
    }

    public function testPlainForgetUsesDelete(): void
    {
        $connection = $this->mockConnection();
        $connection->client()->expects('del')
            ->with('prefix:key')
            ->returns(1);

        $redis = $this->createStore($connection);

        $this->assertTrue($redis->forget('key'));
    }

    public function testIndexedForgetRemovesTheValueAndReverseHashTogether(): void
    {
        $connection = $this->mockConnection();
        $connection->client()->expects('unlink')->with('prefix:_tagged:d:key', 'prefix:_tagged:r:key')->returns(0);

        $this->assertTrue($this->createStore($connection, tags: true)->forget('key'));
    }

    public function testLockReturnsRedisLockInstance(): void
    {
        $lock = $this->createStore($this->mockConnection())->lock('mylock', 10);

        $this->assertInstanceOf(RedisLock::class, $lock);
    }

    public function testLockWithOwner(): void
    {
        $lock = $this->createStore($this->mockConnection())->lock('mylock', 10, 'custom-owner');
        $this->assertSame('custom-owner', $lock->owner());

        $this->assertInstanceOf(RedisLock::class, $lock);
    }

    public function testRestoreLockReturnsRedisLockInstance(): void
    {
        $lock = $this->createStore($this->mockConnection())->restoreLock('mylock', 'owner-123');
        $this->assertSame('owner-123', $lock->owner());

        $this->assertInstanceOf(RedisLock::class, $lock);
    }

    public function testLockUsesLockConnectionWhenSet(): void
    {
        $redisProxy = Double::for(RedisProxy::class)->strict();
        $lockProxy = Double::for(RedisProxy::class)->strict();
        $lockProxy->allows('ensurePrimaryReads');
        $redisFactory = Double::for(Redis::class)->strict();
        $redisFactory->allows('connection')->with('default')->returns($redisProxy);
        $redisFactory->allows('connection')->with('locks')->returns($lockProxy);

        $redis = new RedisStore(
            $redisFactory,
            'prefix:',
            'default',
            lockConnection: 'locks',
        );

        $this->assertSame($lockProxy, $redis->lockConnection());
        $lock = $redis->lock('mylock', 10);

        $this->assertInstanceOf(RedisLock::class, $lock);
    }

    public function testGetRedisReturnsRedis(): void
    {
        $redisFactory = Double::for(Redis::class)->strict();

        $redis = new RedisStore(
            $redisFactory,
            'prefix:',
            'default'
        );

        $this->assertSame($redisFactory, $redis->getRedis());
    }

    public function testConnectionReturnsRedisProxy(): void
    {
        $redisProxy = Double::for(RedisProxy::class)->strict();
        $redisProxy->allows('ensurePrimaryReads');
        $redisFactory = Double::for(Redis::class)->strict();
        $redisFactory->allows('connection')->with('default')->returns($redisProxy);

        $redis = new RedisStore(
            $redisFactory,
            'prefix:',
            'default'
        );

        $this->assertSame($redisProxy, $redis->connection());
    }
}
