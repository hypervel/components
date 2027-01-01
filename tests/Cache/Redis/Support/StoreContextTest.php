<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Redis\Support;

use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Redis\PhpRedisConnection;
use Hypervel\Redis\RedisProxy;
use Hypervel\Tests\Redis\Fixtures\PhpRedisConnectionStub;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Redis;
use RedisException;
use RuntimeException;

class StoreContextTest extends TestCase
{
    use VerifiesDoubles;

    public function testPrefixReturnsConfiguredPrefix(): void
    {
        $context = $this->createContext(prefix: 'myapp:');

        $this->assertSame('myapp:', $context->prefix());
    }

    public function testConnectionNameReturnsConfiguredConnectionName(): void
    {
        $context = $this->createContext(connectionName: 'cache');

        $this->assertSame('cache', $context->connectionName());
    }

    public function testReadManyThrowsWhenMgetReturnsFalse(): void
    {
        $client = Double::for(Redis::class)->strict();
        $client->expects('mget')->with(['prefix:a', 'prefix:b'])->returns(false);
        $client->allows('getLastError')->returns('NOPERM this user has no permissions');
        $connection = (new PhpRedisConnectionStub)->setActiveConnection($client)->shouldTransform(false);
        $context = $this->createContextWithRedisFactory('default', static fn ($callback) => $callback($connection));

        $this->expectException(RedisException::class);
        $this->expectExceptionMessageIs('NOPERM this user has no permissions');

        $context->readMany(['a', 'b']);
    }

    public function testWithConnectionExecutesCallbackAndReturnsResult(): void
    {
        $connection = Double::for(PhpRedisConnection::class)->strict();
        $context = $this->createContextWithRedisFactory('default', function ($callback) use ($connection) {
            return $callback($connection);
        });

        $result = $context->withConnection(function ($actualConnection) use ($connection) {
            $this->assertSame($connection, $actualConnection);

            return 'callback-result';
        });

        $this->assertSame('callback-result', $result);
    }

    public function testWithConnectionCanEnableLaravelStyleTransforms(): void
    {
        $connection = Double::for(PhpRedisConnection::class)->strict();
        $transform = null;
        $context = $this->createContextWithRedisFactory(
            'default',
            function ($callback, bool $shouldTransform) use ($connection, &$transform) {
                $transform = $shouldTransform;

                return $callback($connection);
            },
        );

        $result = $context->withConnection(fn () => 'callback-result', transform: true);

        $this->assertTrue($transform);
        $this->assertSame('callback-result', $result);
    }

    public function testWithConnectionPropagatesExceptions(): void
    {
        $context = $this->createContextWithRedisFactory('default', function ($callback) {
            return $callback(Double::for(PhpRedisConnection::class)->strict());
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Test exception');

        $context->withConnection(function () {
            throw new RuntimeException('Test exception');
        });
    }

    public function testIsClusterReturnsTrueForRedisCluster(): void
    {
        $context = $this->createContextWithRedisFactory('default', function ($callback) {
            return $callback(Double::for(PhpRedisConnection::class)->strict());
        }, isCluster: true);

        $this->assertTrue($context->isCluster());
    }

    public function testIsClusterReturnsFalseForRegularRedis(): void
    {
        $context = $this->createContextWithRedisFactory('default', function ($callback) {
            return $callback(Double::for(PhpRedisConnection::class)->strict());
        }, isCluster: false);

        $this->assertFalse($context->isCluster());
    }

    private function createContext(
        string $connectionName = 'default',
        string $prefix = 'prefix:',
    ): StoreContext {
        return new StoreContext(Double::for(RedisFactory::class)->strict(), $connectionName, $prefix);
    }

    /**
     * Create a context with a mocked Redis factory.
     */
    private function createContextWithRedisFactory(
        string $expectedConnectionName,
        callable $withConnectionHandler,
        string $prefix = 'prefix:',
        ?string $contextConnectionName = null,
        bool $isCluster = false,
    ): StoreContext {
        $contextConnectionName ??= $expectedConnectionName;

        $redisProxy = Double::for(RedisProxy::class)->strict();
        $redisProxy->allows('ensurePrimaryReads');
        $redisProxy->allows('isQueueing')->returns(false);
        $redisProxy->allows('withConnection')
            ->resolves($withConnectionHandler);
        $redisProxy->allows('isCluster')
            ->returns($isCluster);

        $redisFactory = Double::for(RedisFactory::class)->strict();
        $redisFactory->allows('connection')
            ->with($expectedConnectionName)
            ->returns($redisProxy);

        return new StoreContext($redisFactory, $contextConnectionName, $prefix);
    }
}
