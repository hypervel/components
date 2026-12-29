<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console\Scheduling;

use BadMethodCallException;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Exceptions\NotSupportedException;
use Hypervel\Cache\Repository;
use Hypervel\Cache\StackStore;
use Hypervel\Cache\StorageStore;
use Hypervel\Console\CacheCommandMutex;
use Hypervel\Console\Command;
use Hypervel\Console\Scheduling\CacheEventMutex;
use Hypervel\Console\Scheduling\CacheSchedulingMutex;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\Cache\Fixtures\ArrayFilesystem;
use Hypervel\Tests\Console\Fixtures\FakeCacheFactory;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class CacheEventMutexTest extends TestCase
{
    use VerifiesDoubles;

    protected CacheEventMutex $cacheMutex;

    protected Event $event;

    protected FakeCacheFactory $cacheFactory;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cacheFactory = new FakeCacheFactory(new Repository(new ArrayStore));
        $this->cacheMutex = new CacheEventMutex($this->cacheFactory);
        $this->event = new Event($this->cacheMutex, 'command');
    }

    public function testRejectsAStoreWithoutLocks(): void
    {
        $this->cacheFactory->repository = new Repository(new StorageStore(new ArrayFilesystem));

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('does not support locks');
        $this->cacheMutex->acquire($this->event);
    }

    public function testCustomConnection(): void
    {
        $this->cacheMutex->useStore('test');

        $this->assertNotNull($this->cacheMutex->acquire($this->event));
        $this->assertSame('test', $this->cacheFactory->name);
    }

    public function testPreventOverlap(): void
    {
        $this->assertNotNull($this->cacheMutex->acquire($this->event));
    }

    public function testPreventOverlapFails(): void
    {
        $this->cacheMutex->acquire($this->event);

        $this->assertNull($this->cacheMutex->acquire($this->event));
    }

    public function testOverlapsForNonRunningTask(): void
    {
        $this->assertFalse($this->cacheMutex->exists($this->event));
    }

    public function testOverlapsForRunningTask(): void
    {
        $this->cacheMutex->acquire($this->event);

        $this->assertTrue($this->cacheMutex->exists($this->event));
    }

    public function testMutexChecksNeverAcquireOrReleaseLocks(): void
    {
        $lock = Double::for(Lock::class)->strict();
        $lock->expects('isLocked')->times(3)->returns(false);
        $repository = Double::for(CacheRepository::class)->strict();
        $repository->expects('lock')->times(3)->returns($lock);
        $this->cacheFactory->repository = $repository;

        $this->assertFalse($this->cacheMutex->exists($this->event));
        $this->assertFalse((new CacheSchedulingMutex($this->cacheFactory))->exists($this->event, CarbonImmutable::now()));
        $this->assertFalse((new CacheCommandMutex($this->cacheFactory))->exists(new Command('demo')));
    }

    public function testResetOverlap(): void
    {
        $this->cacheMutex->acquire($this->event);

        $this->cacheMutex->forceRelease($this->event);

        $this->assertFalse($this->cacheMutex->exists($this->event));
    }

    public function testRejectsACompositeStoreWithoutLocks(): void
    {
        $this->cacheFactory->repository = new Repository(new StackStore([new StorageStore(new ArrayFilesystem)]));

        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessage('does not support locks');
        $this->cacheMutex->acquire($this->event);
    }
}
