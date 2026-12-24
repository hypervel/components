<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Queue\QueuedListenersTest;

use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Events\CallQueuedListener;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Queue;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\ExpectationFailedException;

class QueuedListenersTest extends TestCase
{
    public function testListenersCanBeQueuedOptionally(): void
    {
        Queue::fake();

        Event::listen(QueuedListenersTestEvent::class, QueuedListenersTestListenerShouldQueue::class);
        Event::listen(QueuedListenersTestEvent::class, QueuedListenersTestListenerShouldNotQueue::class);

        Event::dispatch(
            new QueuedListenersTestEvent
        );

        Queue::assertPushed(CallQueuedListener::class, function ($job) {
            return $job->class == QueuedListenersTestListenerShouldQueue::class;
        });

        $this->assertCount(1, Queue::listenersPushed(QueuedListenersTestListenerShouldQueue::class));
        $this->assertCount(
            0,
            Queue::listenersPushed(
                QueuedListenersTestListenerShouldQueue::class,
                fn ($event, $handler, $queue, $data) => $queue === 'not-a-real-queue'
            )
        );
        $this->assertCount(
            1,
            Queue::listenersPushed(
                QueuedListenersTestListenerShouldQueue::class,
                fn (QueuedListenersTestEvent $event) => $event->value === 100
            )
        );

        Queue::assertNotPushed(CallQueuedListener::class, function ($job) {
            return $job->class == QueuedListenersTestListenerShouldNotQueue::class;
        });
        $this->assertCount(0, Queue::listenersPushed(QueuedListenersTestListenerShouldNotQueue::class));
    }

    public function testQueuedListenersCanBeAssertedUsingTheirClass(): void
    {
        Queue::fake();

        Event::listen(QueuedListenersTestEvent::class, QueuedListenersTestListenerShouldQueue::class);
        Event::listen(QueuedListenersTestEvent::class, QueuedListenersTestListenerShouldNotQueue::class);

        Event::dispatch(
            new QueuedListenersTestEvent
        );

        Queue::assertPushed(QueuedListenersTestListenerShouldQueue::class);
        Queue::assertPushed(QueuedListenersTestListenerShouldQueue::class, fn (QueuedListenersTestEvent $event) => $event->value === 100);
        Queue::assertNotPushed(QueuedListenersTestListenerShouldNotQueue::class);
    }

    public function testAssertNotPushedFailsWhenTheListenerWasQueued(): void
    {
        Queue::fake();

        Event::listen(QueuedListenersTestEvent::class, QueuedListenersTestListenerShouldQueue::class);

        Event::dispatch(
            new QueuedListenersTestEvent
        );

        $this->expectException(ExpectationFailedException::class);

        Queue::assertNotPushed(QueuedListenersTestListenerShouldQueue::class);
    }
}

class QueuedListenersTestEvent
{
    public int $value = 100;
}

class QueuedListenersTestListenerShouldQueue implements ShouldQueue
{
    public function shouldQueue(): bool
    {
        return true;
    }
}

class QueuedListenersTestListenerShouldNotQueue implements ShouldQueue
{
    public function shouldQueue(): bool
    {
        return false;
    }
}
