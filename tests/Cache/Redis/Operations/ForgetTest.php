<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Redis\Operations;

use Hypervel\Tests\Cache\Redis\RedisCacheTestCase;

/**
 * Tests for the Forget operation.
 */
class ForgetTest extends RedisCacheTestCase
{
    public function testForgetReturnsTrueWhenKeyExists(): void
    {
        $connection = $this->mockConnection();
        $connection->client()->expects('del')->with('prefix:foo')->returns(1);

        $redis = $this->createStore($connection);
        $this->assertTrue($redis->forget('foo'));
    }

    public function testForgetSucceedsWhenKeyDoesNotExist(): void
    {
        $connection = $this->mockConnection();
        $connection->client()->expects('del')->with('prefix:nonexistent')->returns(0);

        $redis = $this->createStore($connection);
        $this->assertTrue($redis->forget('nonexistent'));
    }

    public function testForgetManyKeysDeletesEveryKeyInOnePipeline(): void
    {
        $connection = $this->mockConnection();
        $client = $connection->client();
        $client->expects('pipeline')->returns($client)->ordered();
        $client->expects('del')->with('prefix:foo')->returns($client)->ordered();
        $client->expects('del')->with('prefix:missing')->returns($client)->ordered();
        $client->expects('del')->with('prefix:failed')->returns($client)->ordered();
        $client->expects('exec')->returns([1, 0, false])->ordered();

        $this->assertSame([true, true, false], $this->createStore($connection)->forgetManyKeys(['foo', 'missing', 'failed']));
    }

    public function testForgetManyKeysDeletesEachKeySeparatelyInClusterMode(): void
    {
        [$store, $client] = $this->createClusterStore();
        $client->expects('del')->with('prefix:foo')->returns(1)->ordered();
        $client->expects('del')->with('prefix:fizz')->returns(1)->ordered();

        // Results are positional, as from the pipeline, whatever the caller's keys are.
        $this->assertSame([true, true], $store->forgetManyKeys([3 => 'foo', 7 => 'fizz']));
    }
}
