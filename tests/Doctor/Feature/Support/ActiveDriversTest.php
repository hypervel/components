<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Support;

use Hypervel\Doctor\Support\ActiveDrivers;
use Hypervel\Tests\Doctor\TestCase;
use LogicException;

class ActiveDriversTest extends TestCase
{
    public function testNullIsALiteralCacheNameButAReservedQueueConnection(): void
    {
        config([
            'cache.default' => 'null',
            'cache.stores.null' => ['driver' => 'redis', 'connection' => 'signals'],
            'queue.default' => 'null',
            'queue.connections.null' => ['driver' => 'redis'],
            'session.driver' => null,
        ]);

        $this->assertSame(['signals'], ActiveDrivers::redisConnections());

        $this->app->make('cache')->extend('redis', static fn () => throw new LogicException('Discovery should not build stores.'));
        $this->assertSame([], ActiveDrivers::redisConnections());
    }

    public function testMailerDiscoveryRequiresAnExplicitCompositeTransport(): void
    {
        config(['mail.mailers.failover' => ['mailers' => ['log']]]);

        $this->assertSame(['failover'], ActiveDrivers::mailers('failover'));
    }
}
