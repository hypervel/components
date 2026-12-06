<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Events\QueuedClosureListenerTest;

use Hypervel\Events\CallQueuedListener;
use Hypervel\Events\InvokeQueuedClosure;
use Hypervel\Support\Facades\Bus;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\TestCase;
use Laravel\SerializableClosure\SerializableClosure;

use function call_user_func;
use function is_callable;

class QueuedClosureListenerTest extends TestCase
{
    public function testAnonymousQueuedListenerIsQueued(): void
    {
        Bus::fake();

        Event::listen(\Hypervel\Events\queueable(function (TestEvent $event) {
        })->catch(function (TestEvent $event) {
        })->onConnection(null)->onQueue(null));

        Event::dispatch(new TestEvent);

        Bus::assertDispatched(CallQueuedListener::class, function ($job) {
            return $job->class === InvokeQueuedClosure::class;
        });
    }

    public function testAnonymousQueuedListenerIsQueuedOnMessageGroup(): void
    {
        $messageGroup = 'group-1';

        Bus::fake();

        Event::listen(\Hypervel\Events\queueable(function (TestEvent $event) {
        })->catch(function (TestEvent $event) {
        })->onConnection(null)->onQueue(null)->onGroup($messageGroup));

        Event::dispatch(new TestEvent);

        Bus::assertDispatched(CallQueuedListener::class, function ($job) use ($messageGroup) {
            return $job->messageGroup === $messageGroup;
        });
    }

    public function testAnonymousQueuedListenerAcceptsAnIntBackedEnumMessageGroup(): void
    {
        Bus::fake();

        Event::listen(\Hypervel\Events\queueable(function (TestEvent $event): void {
        })->onGroup(TestMessageGroup::First));

        Event::dispatch(new TestEvent);

        Bus::assertDispatched(CallQueuedListener::class, function ($job): bool {
            return $job->messageGroup === TestMessageGroup::First->value;
        });
    }

    public function testAnonymousQueuedListenerNormalizesEnumConnectionAndQueueIdentifiers(): void
    {
        Bus::fake();

        Event::listen(\Hypervel\Events\queueable(function (TestEvent $event): void {
        })->onConnection(TestQueueIdentifier::Zero)->onQueue(TestQueueUnitIdentifier::Primary));

        Event::dispatch(new TestEvent);

        Bus::assertDispatched(CallQueuedListener::class, function ($job): bool {
            return $job->connection === '0' && $job->queue === 'Primary';
        });
    }

    public function testAnonymousQueuedListenerIsQueuedWithDeduplicator(): void
    {
        $deduplicator = fn ($payload, $queue) => 'deduplicator-1';

        Bus::fake();

        Event::listen(\Hypervel\Events\queueable(function (TestEvent $event) {
        })->catch(function (TestEvent $event) {
        })->onConnection(null)->onQueue(null)->withDeduplicator($deduplicator));

        Event::dispatch(new TestEvent);

        Bus::assertDispatched(CallQueuedListener::class, function ($job) {
            $this->assertInstanceOf(SerializableClosure::class, $job->deduplicator);

            return is_callable($job->deduplicator) && call_user_func($job->deduplicator, '', null) === 'deduplicator-1';
        });
    }

    public function testAnonymousQueuedListenerAcceptsAnArrayCallableDeduplicator(): void
    {
        $deduplicator = [new QueuedClosureDeduplicator, 'resolve'];

        Bus::fake();

        Event::listen(\Hypervel\Events\queueable(function (TestEvent $event): void {
        })->withDeduplicator($deduplicator));

        Event::dispatch(new TestEvent);

        Bus::assertDispatched(CallQueuedListener::class, function ($job): bool {
            $this->assertIsCallable($job->deduplicator);

            return call_user_func($job->deduplicator, '', null) === 'array-deduplicator';
        });
    }
}

class TestEvent
{
}

enum TestMessageGroup: int
{
    case First = 1;
}

enum TestQueueIdentifier: int
{
    case Zero = 0;
}

enum TestQueueUnitIdentifier
{
    case Primary;
}

class QueuedClosureDeduplicator
{
    public function resolve(string $payload, mixed $queue): string
    {
        return 'array-deduplicator';
    }
}
