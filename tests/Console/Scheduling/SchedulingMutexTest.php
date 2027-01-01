<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console\Scheduling;

use Hypervel\Cache\CacheManager;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Console\Scheduling\SchedulingMutex;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use Hypervel\Tests\TestCase;

class SchedulingMutexTest extends TestCase
{
    protected SchedulingMutex $mutex;

    protected Event $event;

    protected CarbonImmutable $time;

    private CacheManager $cache;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cache = CoordinationCache::make();
        $this->mutex = new SchedulingMutex($this->cache);
        $this->event = new Event(new EventMutex($this->cache), 'command');
        $this->time = CarbonImmutable::now();
    }

    public function testMinuteClaimExpiresAfterAnHour(): void
    {
        CarbonImmutable::setTestNow($this->time);
        $lock = $this->cache->coordinationStore()->lock($this->event->mutexName() . $this->time->format('Hi'));

        $this->assertTrue($this->mutex->create($this->event, $this->time));
        $this->assertTrue($lock->isLocked());

        CarbonImmutable::setTestNow($this->time->addSeconds(3599));
        $this->assertTrue($lock->isLocked());

        CarbonImmutable::setTestNow($this->time->addSeconds(3600));
        $this->assertFalse($lock->isLocked());
    }

    public function testCanClaimMinute(): void
    {
        $this->assertTrue($this->mutex->create($this->event, $this->time));
    }

    public function testPreventsMultipleRuns(): void
    {
        $this->mutex->create($this->event, $this->time);

        $this->assertFalse($this->mutex->create($this->event, $this->time));
    }

    public function testChecksForNonRunSchedule(): void
    {
        $this->assertFalse($this->mutex->exists($this->event, $this->time));
    }

    public function testChecksForAlreadyRunSchedule(): void
    {
        $this->mutex->create($this->event, $this->time);

        $this->assertTrue($this->mutex->exists($this->event, $this->time));
    }
}
