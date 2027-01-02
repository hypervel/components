<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use BadMethodCallException;
use Hypervel\Cache\RedisStore;
use Hypervel\Contracts\Redis\Factory;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class CacheRedisStoreTest extends TestCase
{
    use VerifiesDoubles;

    public function testSupportsFlushingLocksOnSharedAndSeparateConnections(): void
    {
        $factory = Double::for(Factory::class)->strict();
        $this->assertTrue((new RedisStore($factory))->supportsFlushingLocks());
        $this->assertTrue((new RedisStore($factory, lockConnection: 'locks'))->supportsFlushingLocks());
    }

    public function testUnsupportedTagsCannotDeleteAnEntryOnAnElapsedBatchWrite(): void
    {
        $store = new RedisStore(Double::for(Factory::class)->strict());

        $this->expectException(BadMethodCallException::class);
        $store->putMany(['item' => 'new'], 0, ['items']);
    }

    public function testPrefixIsFixedAtConstruction(): void
    {
        $factory = Double::for(Factory::class)->strict();
        $this->assertSame('prefix:', (new RedisStore($factory, 'prefix:'))->getPrefix());
        $this->assertSame('foo', (new RedisStore($factory, 'foo'))->getPrefix());
        $this->assertSame('', (new RedisStore($factory))->getPrefix());
    }
}
