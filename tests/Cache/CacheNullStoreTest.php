<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use Hypervel\Cache\Events\CacheFlushFailed;
use Hypervel\Cache\Events\CacheFlushing;
use Hypervel\Cache\NullStore;
use Hypervel\Cache\Repository;
use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

use function array_map;

class CacheNullStoreTest extends TestCase
{
    use VerifiesDoubles;

    public function testItemsCanNotBeCached(): void
    {
        $store = new NullStore;
        $store->put('foo', 'bar', 10);
        $this->assertNull($store->get('foo'));
    }

    public function testGetMultipleReturnsMultipleNulls(): void
    {
        $store = new NullStore;

        $this->assertEquals([
            'foo' => null,
            'bar' => null,
        ], $store->many([
            'foo',
            'bar',
        ]));
    }

    public function testIncrementAndDecrementReturnFalse(): void
    {
        $store = new NullStore;
        $this->assertFalse($store->increment('foo'));
        $this->assertFalse($store->decrement('foo'));
        $this->assertFalse($store->decrement('foo', 2));
    }

    public function testTouchReturnsFalse(): void
    {
        $this->assertFalse((new NullStore)->touch('foo', 30));
    }

    public function testRememberNullableAlwaysReRunsCallbackOnNullStore(): void
    {
        $repo = new Repository(new NullStore);

        $count = 0;
        $repo->rememberNullable('k', 60, function () use (&$count) {
            ++$count;
            return null;
        });
        $repo->rememberNullable('k', 60, function () use (&$count) {
            ++$count;
            return null;
        });

        $this->assertSame(2, $count);
    }

    public function testTaggedFlushReportsRejectedTagIdentifierWrites(): void
    {
        $captured = [];
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->returns(true);
        $events->allows('dispatch')->resolves(function (object $event) use (&$captured): void {
            $captured[] = $event;
        });

        $cache = (new Repository(new NullStore, ['store' => 'null']))->tags(['users', 'posts']);
        $cache->setEventDispatcher($events);

        $this->assertFalse($cache->flush());
        $this->assertSame([CacheFlushing::class, CacheFlushFailed::class], array_map(get_class(...), $captured));
        $this->assertSame('null', $captured[1]->storeName);
        $this->assertSame(['users', 'posts'], $captured[1]->tags);
        $this->assertNull($captured[1]->exception);
    }

    public function testLocksCanBeFlushed(): void
    {
        $store = new NullStore;

        $this->assertInstanceOf(CanFlushLocks::class, $store);
        $this->assertTrue($store->supportsFlushingLocks());
        $this->assertTrue($store->flushLocks());
        $this->assertFalse($store->hasSeparateLockStore());
    }
}
