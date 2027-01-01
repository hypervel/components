<?php

declare(strict_types=1);

namespace Hypervel\Tests\Events\CoroutineEventsTest;

use Closure;
use Hypervel\Events\Dispatcher;
use Hypervel\Tests\TestCase;

use function Hypervel\Coroutine\parallel;

class CoroutineEventsTest extends TestCase
{
    public function testPreparedListenersAreSharedAcrossCoroutines(): void
    {
        $dispatcher = new CoroutinePreparationCountingDispatcher;
        $dispatcher->listen('test-event', function () {
            return 'listener-1';
        });

        [$first, $second] = parallel([
            static fn (): array => $dispatcher->getListeners('test-event'),
            static fn (): array => $dispatcher->getListeners('test-event'),
        ]);

        $this->assertSame($first[0], $second[0]);
        $this->assertSame(1, $dispatcher->listenerPreparationCount);
    }

    public function testPreparedListenerBucketIsInvalidatedOnListen(): void
    {
        $dispatcher = new CoroutinePreparationCountingDispatcher;
        $dispatcher->listen('test-event', function () {
            return 'listener-1';
        });

        $dispatcher->getListeners('test-event');
        $this->assertSame(1, $dispatcher->listenerPreparationCount);

        $dispatcher->listen('test-event', function () {
            return 'listener-2';
        });

        $listeners = $dispatcher->getListeners('test-event');
        $this->assertCount(2, $listeners);
        $this->assertSame(3, $dispatcher->listenerPreparationCount);
    }

    public function testPreparedListenerBucketIsRemovedOnForget(): void
    {
        $dispatcher = new CoroutinePreparationCountingDispatcher;
        $dispatcher->listen('test-event', function () {
            return 'listener-1';
        });

        $dispatcher->getListeners('test-event');
        $dispatcher->forget('test-event');

        $this->assertSame([], $dispatcher->getListeners('test-event'));
        $this->assertSame(1, $dispatcher->listenerPreparationCount);
    }

    public function testPreparedWildcardListenerBucketIsInvalidatedOnListen(): void
    {
        $dispatcher = new CoroutinePreparationCountingDispatcher;
        $dispatcher->listen('test-*', function () {
            return 'listener-1';
        });

        $first = $dispatcher->getListeners('test-first');
        $this->assertSame(1, $dispatcher->listenerPreparationCount);

        $dispatcher->listen('test-*', function () {
            return 'listener-2';
        });

        $second = $dispatcher->getListeners('test-second');
        $third = $dispatcher->getListeners('test-third');

        $this->assertCount(1, $first);
        $this->assertCount(2, $second);
        $this->assertSame($second[0], $third[0]);
        $this->assertSame($second[1], $third[1]);
        $this->assertSame(3, $dispatcher->listenerPreparationCount);
    }
}

class CoroutinePreparationCountingDispatcher extends Dispatcher
{
    public int $listenerPreparationCount = 0;

    public function makeListener(array|callable|string $listener, bool $wildcard = false): Closure
    {
        ++$this->listenerPreparationCount;

        return parent::makeListener($listener, $wildcard);
    }
}
