<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\CoroutineCleanup;
use Hypervel\Tests\TestCase;
use RuntimeException;
use stdClass;
use WeakReference;

class CoroutineCleanupTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    public function testCleanupVisitsOnlyLiveObjectsAndFinishesBeforeRethrowing(): void
    {
        $failure = new RuntimeException('Disconnect failed');
        $first = new stdClass;
        $second = new stdClass;
        $released = new stdClass;
        $reference = WeakReference::create($released);
        $closed = [];

        CoroutineCleanup::register($released);
        unset($released);
        $this->assertNull($reference->get());

        CoroutineCleanup::register($first, static fn () => throw $failure);
        CoroutineCleanup::register($second, static function (object $resource) use (&$closed): void {
            $closed[] = [$resource, Coroutine::inCoroutine()];
        });

        try {
            CoroutineCleanup::closeAll();
            $this->fail('Expected the cleanup failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame([[$second, true]], $closed);
        unset($first);
        CoroutineCleanup::flushState();
        $this->assertFalse(CoroutineCleanup::isRegistered($second));
    }
}
