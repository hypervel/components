<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console\Scheduling;

use BadMethodCallException;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Exceptions\NotSupportedException;
use Hypervel\Cache\Repository;
use Hypervel\Cache\StackStore;
use Hypervel\Console\Scheduling\CacheEventMutex;
use Hypervel\Console\Scheduling\CacheSchedulingMutex;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\Console\Fixtures\FakeCacheFactory;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class CacheSchedulingMutexTest extends TestCase
{
    use VerifiesDoubles;

    protected CacheSchedulingMutex $cacheMutex;

    protected Event $event;

    protected CarbonImmutable $time;

    protected FakeCacheFactory $cacheFactory;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cacheFactory = new FakeCacheFactory(new Repository(new ArrayStore));
        $this->cacheMutex = new CacheSchedulingMutex($this->cacheFactory);
        $this->event = new Event(new CacheEventMutex($this->cacheFactory), 'command');
        $this->time = CarbonImmutable::now();
    }

    public function testRejectsAStoreWithoutLocks(): void
    {
        $this->cacheFactory->repository = new Repository(Double::for(Store::class)->strict());

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('does not support locks');
        $this->cacheMutex->create($this->event, $this->time);
    }

    public function testMinuteClaimExpiresAfterAnHour(): void
    {
        CarbonImmutable::setTestNow($this->time);
        $lock = $this->cacheFactory->repository->lock($this->event->mutexName() . $this->time->format('Hi'));

        $this->assertTrue($this->cacheMutex->create($this->event, $this->time));
        $this->assertTrue($lock->isLocked());

        CarbonImmutable::setTestNow($this->time->addSeconds(3599));
        $this->assertTrue($lock->isLocked());

        CarbonImmutable::setTestNow($this->time->addSeconds(3600));
        $this->assertFalse($lock->isLocked());
    }

    public function testCanUseCustomConnection(): void
    {
        $this->cacheMutex->useStore('test');

        $this->assertTrue($this->cacheMutex->create($this->event, $this->time));
        $this->assertSame('test', $this->cacheFactory->name);
    }

    public function testCanClaimMinute(): void
    {
        $this->assertTrue($this->cacheMutex->create($this->event, $this->time));
    }

    public function testPreventsMultipleRuns(): void
    {
        $this->cacheMutex->create($this->event, $this->time);

        $this->assertFalse($this->cacheMutex->create($this->event, $this->time));
    }

    public function testChecksForNonRunSchedule(): void
    {
        $this->assertFalse($this->cacheMutex->exists($this->event, $this->time));
    }

    public function testChecksForAlreadyRunSchedule(): void
    {
        $this->cacheMutex->create($this->event, $this->time);

        $this->assertTrue($this->cacheMutex->exists($this->event, $this->time));
    }

    public function testRejectsACompositeStoreWithoutLocks(): void
    {
        $this->cacheFactory->repository = new Repository(new StackStore([Double::for(Store::class)->strict()]));

        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessage('does not support locks');
        $this->cacheMutex->create($this->event, $this->time);
    }
}
