<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Redis\Operations\AnyTag;

use Hypervel\Tests\Cache\Redis\RedisCacheTestCase;
use JMac\Testing\Matching\Argument;
use RedisException;

use function iterator_to_array;
use function serialize;

/**
 * Tests for the GetTagItems operation (union tags).
 */
class GetTagItemsTest extends RedisCacheTestCase
{
    public function testTagItemsReturnsKeyValuePairs(): void
    {
        $connection = $this->mockConnection();

        // GetTaggedKeys mock
        $connection->client()->expects('hlen')
            ->with('prefix:_any:tag:users:entries')
            ->returns(2);
        $connection->client()->expects('hkeys')
            ->with('prefix:_any:tag:users:entries')
            ->returns(['foo', 'bar']);

        $connection->expects('evalWithShaCache')
            ->with(Argument::type('string'), ['prefix:foo:_any:tags', 'prefix:bar:_any:tags', 'prefix:foo', 'prefix:bar'], ['users', 2])
            ->returns([serialize('value1'), serialize('value2')]);

        $redis = $this->createStore($connection);
        $redis->setTagMode('any');
        $items = iterator_to_array($redis->anyTagOps()->getTagItems()->execute(['users']));

        $this->assertSame(['foo' => 'value1', 'bar' => 'value2'], $items);
    }

    public function testTagItemsSkipsNonExistentKeys(): void
    {
        $connection = $this->mockConnection();

        $connection->client()->expects('hlen')
            ->with('prefix:_any:tag:users:entries')
            ->returns(3);
        $connection->client()->expects('hkeys')
            ->with('prefix:_any:tag:users:entries')
            ->returns(['foo', 'bar', 'baz']);

        // bar doesn't exist (returns null)
        $connection->expects('evalWithShaCache')
            ->with(Argument::type('string'), ['prefix:foo:_any:tags', 'prefix:bar:_any:tags', 'prefix:baz:_any:tags', 'prefix:foo', 'prefix:bar', 'prefix:baz'], ['users', 3])
            ->returns([serialize('value1'), null, serialize('value3')]);

        $redis = $this->createStore($connection);
        $redis->setTagMode('any');
        $items = iterator_to_array($redis->anyTagOps()->getTagItems()->execute(['users']));

        $this->assertSame(['foo' => 'value1', 'baz' => 'value3'], $items);
    }

    public function testTagItemsDeduplicatesAcrossTags(): void
    {
        $connection = $this->mockConnection();

        // First tag 'users' has keys foo, bar
        $connection->client()->expects('hlen')
            ->with('prefix:_any:tag:users:entries')
            ->returns(2);
        $connection->client()->expects('hkeys')
            ->with('prefix:_any:tag:users:entries')
            ->returns(['foo', 'bar']);

        // Second tag 'posts' has keys bar, baz (bar is duplicate)
        $connection->client()->expects('hlen')
            ->with('prefix:_any:tag:posts:entries')
            ->returns(2);
        $connection->client()->expects('hkeys')
            ->with('prefix:_any:tag:posts:entries')
            ->returns(['bar', 'baz']);

        $connection->expects('evalWithShaCache')
            ->with(Argument::type('string'), ['prefix:foo:_any:tags', 'prefix:bar:_any:tags', 'prefix:foo', 'prefix:bar'], ['users', 2])
            ->returns([serialize('v1'), serialize('v2')]);
        $connection->expects('evalWithShaCache')
            ->with(Argument::type('string'), ['prefix:baz:_any:tags', 'prefix:baz'], ['posts', 1]) // bar already seen, only baz
            ->returns([serialize('v3')]);

        $redis = $this->createStore($connection);
        $redis->setTagMode('any');
        $items = iterator_to_array($redis->anyTagOps()->getTagItems()->execute(['users', 'posts']));

        // bar should only appear once
        $this->assertCount(3, $items);
        $this->assertSame('v1', $items['foo']);
        $this->assertSame('v2', $items['bar']);
        $this->assertSame('v3', $items['baz']);
    }

    public function testClusterTagItemsThrowsWhenTheMembershipCheckFails(): void
    {
        [$store, $client] = $this->createClusterStore(tagMode: 'any');
        $client->expects('hlen')->returns(1);
        $client->expects('hkeys')->returns(['report']);
        $client->expects('mget')->returns(['value']);
        $client->expects('sismember')->returns(false);
        $client->expects('getLastError')->returns('BUSY');

        $this->expectException(RedisException::class);
        $this->expectExceptionMessageIs('BUSY');

        iterator_to_array($store->anyTagOps()->getTagItems()->execute(['users']));
    }

    public function testClusterTagItemsThrowsWhenMgetReturnsFalse(): void
    {
        [$redis, $client] = $this->createClusterStore(tagMode: 'any');

        $client->expects('hlen')->with('prefix:_any:tag:users:entries')->returns(2);
        $client->expects('hkeys')->with('prefix:_any:tag:users:entries')->returns(['foo', 'bar']);
        $client->expects('mget')->with(['prefix:foo', 'prefix:bar'])->returns(false);
        $client->expects('getLastError')->returns('CLUSTERDOWN Hash slot not served');
        $client->expects('sismember')->never();

        $this->expectException(RedisException::class);
        $this->expectExceptionMessageIs('CLUSTERDOWN Hash slot not served');

        iterator_to_array($redis->anyTagOps()->getTagItems()->execute(['users']));
    }
}
