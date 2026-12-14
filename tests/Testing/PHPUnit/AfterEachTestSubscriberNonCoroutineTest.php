<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing\PHPUnit;

use Hypervel\Context\CoroutineContext;
use Hypervel\Support\Once;
use Hypervel\Testing\PHPUnit\AfterEachTestSubscriber;
use Hypervel\Tests\TestCase;
use stdClass;
use WeakReference;

use function gc_enabled;

class AfterEachTestSubscriberNonCoroutineTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    public function testFrameworkCleanupLeavesTheNonCoroutineContextEmpty(): void
    {
        Once::disable();
        Once::instance();

        $this->assertNotEmpty(CoroutineContext::getContainer());

        (new class extends AfterEachTestSubscriber {
            public function flushFrameworkStateForTest(): void
            {
                $this->flushFrameworkState();
            }
        })->flushFrameworkStateForTest();

        $this->assertSame([], CoroutineContext::getContainer());
    }

    public function testFlushStateAfterTestCollectsCyclesReleasedByFrameworkCleanupWhenGarbageCollectionIsEnabled(): void
    {
        $garbageCollectionEnabled = gc_enabled();

        $cycle = new stdClass;
        $cycle->self = $cycle;
        $reference = WeakReference::create($cycle);
        CoroutineContext::set('__test.cycle', $cycle);
        unset($cycle);

        (new AfterEachTestSubscriber)->flushStateAfterTest();

        $this->assertSame($garbageCollectionEnabled, $reference->get() === null);
    }
}
