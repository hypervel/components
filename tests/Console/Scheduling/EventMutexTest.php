<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console\Scheduling;

use Hypervel\Cache\CacheManager;
use Hypervel\Console\Command;
use Hypervel\Console\CommandMutex;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Console\Scheduling\SchedulingMutex;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class EventMutexTest extends TestCase
{
    use VerifiesDoubles;

    protected EventMutex $mutex;

    protected Event $event;

    private CacheManager $cache;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cache = CoordinationCache::make();
        $this->mutex = new EventMutex($this->cache);
        $this->event = new Event($this->mutex, 'command');
    }

    public function testPreventOverlap(): void
    {
        $this->assertNotNull($this->mutex->acquire($this->event));
    }

    public function testPreventOverlapFails(): void
    {
        $this->mutex->acquire($this->event);

        $this->assertNull($this->mutex->acquire($this->event));
    }

    public function testOverlapsForNonRunningTask(): void
    {
        $this->assertFalse($this->mutex->exists($this->event));
    }

    public function testOverlapsForRunningTask(): void
    {
        $this->mutex->acquire($this->event);

        $this->assertTrue($this->mutex->exists($this->event));
    }

    public function testMutexChecksNeverAcquireOrReleaseLocks(): void
    {
        $lock = Double::for(Lock::class)->strict();
        $lock->expects('isLocked')->times(3)->returns(false);
        $repository = Double::for(CacheRepository::class)->strict();
        $repository->expects('lock')->times(3)->returns($lock);
        $this->cache = CoordinationCache::using($repository);
        $this->mutex = new EventMutex($this->cache);

        $this->assertFalse($this->mutex->exists($this->event));
        $this->assertFalse((new SchedulingMutex($this->cache))->exists($this->event, CarbonImmutable::now()));
        $this->assertFalse((new CommandMutex($this->cache))->exists(new Command('demo')));
    }

    public function testResetOverlap(): void
    {
        $this->mutex->acquire($this->event);

        $this->mutex->forceRelease($this->event);

        $this->assertFalse($this->mutex->exists($this->event));
    }
}
