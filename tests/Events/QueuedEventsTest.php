<?php

declare(strict_types=1);

namespace Hypervel\Tests\Events\QueuedEventsTest;

use Carbon\CarbonInterface;
use Exception;
use Hypervel\Bus\DebounceLock;
use Hypervel\Bus\Dispatcher as BusDispatcher;
use Hypervel\Bus\DispatchLockContext;
use Hypervel\Bus\UniqueLock;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Repository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Queue\Factory as QueueFactory;
use Hypervel\Contracts\Queue\Queue;
use Hypervel\Contracts\Queue\ShouldBeUnique;
use Hypervel\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Events\CallQueuedListener;
use Hypervel\Events\Dispatcher;
use Hypervel\Queue\Attributes\Backoff;
use Hypervel\Queue\Attributes\CountCrashesAsExceptions;
use Hypervel\Queue\Attributes\DebounceFor;
use Hypervel\Queue\Attributes\Delay;
use Hypervel\Queue\CallQueuedHandler;
use Hypervel\Queue\Events\UniqueJobSkipped;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Queue\Jobs\FakeJob;
use Hypervel\Queue\QueueManager;
use Hypervel\Queue\QueueRoutes;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Testing\Fakes\QueueFake;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use Laravel\SerializableClosure\SerializableClosure;
use LogicException;

use function call_user_func;
use function count;
use function hash;
use function is_callable;
use function serialize;

class QueuedEventsTest extends TestCase
{
    use VerifiesDoubles;

    public function testQueuedEventHandlersAreQueued(): void
    {
        $d = new Dispatcher;

        $fakeQueue = new QueueFake(new Container);

        $d->setQueueResolver(function () use ($fakeQueue): QueueFake {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherQueuedHandler::class . '@someMethod');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertPushedOnce(CallQueuedListener::class);
        $fakeQueue->assertPushedOn(null, CallQueuedListener::class);
    }

    public function testConstructorlessListenerLeavesPromotedCommitOptionUnset(): void
    {
        $dispatcher = new Dispatcher;
        $queue = new QueueFake(new Container);
        $dispatcher->setQueueResolver(fn () => $queue);
        $dispatcher->listen('changed', ListenerWithPromotedCommitOption::class);

        $dispatcher->dispatch('changed');

        $queue->assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job) => $job->afterCommit === null);
    }

    public function testQueuedListenerHooksDistinguishAnEmptyPayloadFromAnExplicitNull(): void
    {
        $dispatcher = new Dispatcher;
        $queue = new QueueFake(new Container);
        $dispatcher->setQueueResolver(fn () => $queue);
        $dispatcher->listen('changed', QueueOnNullListener::class);

        $dispatcher->dispatch('changed');
        $queue->assertNothingPushed();

        $dispatcher->dispatch('changed', [null]);
        $queue->assertPushedOn('cleared', CallQueuedListener::class);
    }

    public function testQueuedEnumEventsRemainSerializable(): void
    {
        $dispatcher = new Dispatcher;
        $queue = new QueueFake(new Container);

        $dispatcher->setQueueResolver(fn () => $queue);
        $dispatcher->listen(QueuedEvent::class, TestDispatcherQueuedHandler::class . '@handle');
        $dispatcher->dispatch(QueuedEvent::Created);

        $queue->assertPushed(CallQueuedListener::class, function (CallQueuedListener $job): bool {
            $clone = clone $job;

            $this->assertSame(QueuedEvent::Created, $clone->data[0]);
            $this->assertIsString(serialize($clone));

            return true;
        });
    }

    public function testCustomizedQueuedEventHandlersAreQueued(): void
    {
        $d = new Dispatcher;

        $fakeQueue = new QueueFake(new Container);

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherConnectionQueuedHandler::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertPushedOn('my_queue', CallQueuedListener::class);
    }

    public function testQueueIsSetByGetQueue(): void
    {
        $d = new Dispatcher;

        $fakeQueue = new QueueFake(new Container);

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherGetQueue::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertPushedOn('some_other_queue', CallQueuedListener::class);
    }

    public function testQueueIsSetByGetConnection(): void
    {
        $d = new Dispatcher;
        $factory = Double::for(QueueFactory::class)->strict();
        $queue = Double::for(Queue::class)->strict();

        $factory->expects('connection')->with('some_other_connection')->returns($queue);
        $queue->expects('pushOn')->with(null, Argument::type(CallQueuedListener::class));

        $d->setQueueResolver(function () use ($factory) {
            return $factory;
        });

        $d->listen('some.event', TestDispatcherGetConnection::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);
    }

    public function testEnumQueueAndConnectionResultsAreNormalizedBeforeDispatch(): void
    {
        $dispatcher = new Dispatcher;
        $factory = Double::for(QueueFactory::class)->strict();
        $queue = Double::for(Queue::class)->strict();

        $factory->expects('connection')->with('0')->returns($queue);
        $queue->expects('pushOn')->with('1', Argument::type(CallQueuedListener::class));

        $dispatcher->setQueueResolver(fn () => $factory);
        $dispatcher->listen('some.event', TestDispatcherGetEnumQueueAndConnection::class . '@handle');
        $dispatcher->dispatch('some.event', ['foo', 'bar']);
    }

    public function testDelayIsSetByWithDelay(): void
    {
        $d = new Dispatcher;
        $factory = Double::for(QueueFactory::class)->strict();
        $queue = Double::for(Queue::class)->strict();

        $factory->expects('connection')->with(null)->returns($queue);
        $queue->expects('laterOn')->with(null, 20, Argument::type(CallQueuedListener::class));

        $d->setQueueResolver(function () use ($factory) {
            return $factory;
        });

        $d->listen('some.event', TestDispatcherGetDelay::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);
    }

    public function testDelayIsSetByAttribute(): void
    {
        $d = new Dispatcher;
        $factory = Double::for(QueueFactory::class)->strict();
        $queue = Double::for(Queue::class)->strict();

        $factory->expects('connection')->with(null)->returns($queue);
        $queue->expects('laterOn')->with(null, 30, Argument::type(CallQueuedListener::class));

        $d->setQueueResolver(function () use ($factory) {
            return $factory;
        });

        $d->listen('some.event', TestDispatcherGetDelayFromAttribute::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);
    }

    public function testWithDelayOverridesDelayAttribute(): void
    {
        $d = new Dispatcher;
        $factory = Double::for(QueueFactory::class)->strict();
        $queue = Double::for(Queue::class)->strict();

        $factory->expects('connection')->with(null)->returns($queue);
        $queue->expects('laterOn')->with(null, 20, Argument::type(CallQueuedListener::class));

        $d->setQueueResolver(function () use ($factory) {
            return $factory;
        });

        $d->listen('some.event', TestDispatcherGetDelayMethodOverridesAttribute::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);
    }

    public function testQueueIsSetByGetQueueDynamically(): void
    {
        $d = new Dispatcher;

        $fakeQueue = new QueueFake(new Container);

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherGetQueueDynamically::class . '@handle');
        $d->dispatch('some.event', [['useHighPriorityQueue' => true], 'bar']);

        $fakeQueue->assertPushedOn('p0', CallQueuedListener::class);
    }

    public function testQueueIsSetByGetConnectionDynamically(): void
    {
        $d = new Dispatcher;
        $queueManager = $this->createMock(QueueManager::class);
        $queue = $this->createMock(Queue::class);

        $queueManager->expects($this->once())
            ->method('connection')
            ->with('redis')
            ->willReturn($queue);

        $queue->expects($this->once())
            ->method('pushOn')
            ->with(null, $this->isInstanceOf(CallQueuedListener::class));

        $d->setQueueResolver(function () use ($queueManager) {
            return $queueManager;
        });

        $d->listen('some.event', TestDispatcherGetConnectionDynamically::class . '@handle');
        $d->dispatch('some.event', [
            ['shouldUseRedisConnection' => true],
            'bar',
        ]);
    }

    public function testQueueIsSetUsingQueueRoutes(): void
    {
        $container = new Container;
        $d = new Dispatcher($container);

        $queueRoutes = new QueueRoutes;
        $queueRoutes->set(TestDispatcherQueueRoutes::class, 'event-queue', 'event-connection');
        $container->instance('queue.routes', $queueRoutes);

        $factory = Double::for(QueueFactory::class)->strict();
        $queue = new QueueFake($container);

        $factory->expects('connection')->with('event-connection')->returns($queue);

        Container::setInstance($container);

        $d->setQueueResolver(function () use ($factory): QueueFactory {
            return $factory;
        });

        $d->listen('some.event', TestDispatcherQueueRoutes::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $queue->assertPushedOnce(CallQueuedListener::class);
        $queue->assertPushedOn('event-queue', CallQueuedListener::class);
    }

    public function testConnectionIsSetUsingForwardedQueue(): void
    {
        $container = new Container;
        $d = new Dispatcher($container);

        $queueRoutes = new QueueRoutes;
        $queueRoutes->forward('reports', 'processing', 'cloud');
        $container->instance('queue.routes', $queueRoutes);

        $factory = Double::for(QueueFactory::class)->strict();
        $queue = new QueueFake($container);
        $factory->expects('connection')->with('cloud')->returns($queue);

        Container::setInstance($container);
        $d->setQueueResolver(fn (): QueueFactory => $factory);
        $d->listen('some.event', TestDispatcherForwardedQueue::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $queue->assertPushedOnce(CallQueuedListener::class);
        $queue->assertPushedOn('reports', CallQueuedListener::class);
    }

    public function testForwardedConnectionUsesTheDynamicallySelectedQueue(): void
    {
        Container::setInstance($container = new Container);
        $dispatcher = new Dispatcher($container);
        $routes = new QueueRoutes;
        $routes->forward('my_queue', 'unused', 'wrong-connection');
        $routes->forward('some_other_queue', 'processing', 'cloud');
        $container->instance('queue.routes', $routes);
        $factory = Double::for(QueueFactory::class)->strict();
        $queue = Double::for(Queue::class)->strict();
        $factory->expects('connection')->with('cloud')->returns($queue);
        $queue->expects('pushOn')->with('some_other_queue', Argument::type(CallQueuedListener::class));

        $dispatcher->setQueueResolver(fn (): QueueFactory => $factory);
        $dispatcher->listen('some.event', TestDispatcherGetQueue::class . '@handle');
        $dispatcher->dispatch('some.event', ['foo', 'bar']);
    }

    public function testDelayIsSetByWithDelayDynamically(): void
    {
        $d = new Dispatcher;
        $factory = Double::for(QueueFactory::class)->strict();
        $queue = Double::for(Queue::class)->strict();

        $factory->expects('connection')->with(null)->returns($queue);
        $queue->expects('laterOn')->with(null, 60, Argument::type(CallQueuedListener::class));

        $d->setQueueResolver(function () use ($factory) {
            return $factory;
        });

        $d->listen('some.event', TestDispatcherGetDelayDynamically::class . '@handle');
        $d->dispatch('some.event', [['useHighDelay' => true], 'bar']);
    }

    public function testQueuePropagateRetryUntilAndMaxExceptions(): void
    {
        $d = new Dispatcher;

        $fakeQueue = new QueueFake(new Container);

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherOptions::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertPushed(CallQueuedListener::class, function ($job) {
            return $job->maxExceptions === 1 && $job->retryUntil !== null;
        });
    }

    public function testQueuePropagatesCountCrashesAsExceptions(): void
    {
        $dispatcher = new Dispatcher;
        $fakeQueue = new QueueFake(new Container);
        $dispatcher->setQueueResolver(function () use ($fakeQueue): QueueFake {
            return $fakeQueue;
        });

        $dispatcher->listen('some.event', TestDispatcherCountCrashesAsExceptionsAttribute::class . '@handle');
        $dispatcher->listen('some.event', TestDispatcherCountCrashesAsExceptionsProperty::class . '@handle');
        $dispatcher->listen('other.event', TestDispatcherOptions::class . '@handle');
        $dispatcher->dispatch('some.event', ['foo']);
        $dispatcher->dispatch('other.event', ['foo']);

        $fakeQueue->assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === TestDispatcherCountCrashesAsExceptionsAttribute::class && $job->countCrashesAsExceptions === true);
        $fakeQueue->assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === TestDispatcherCountCrashesAsExceptionsProperty::class && $job->countCrashesAsExceptions === true);
        $fakeQueue->assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === TestDispatcherOptions::class && $job->countCrashesAsExceptions === false);
    }

    public function testQueuePropagateTries(): void
    {
        $d = new Dispatcher;

        $fakeQueue = new QueueFake(new Container);

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherOptions::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertPushed(CallQueuedListener::class, function ($job) {
            return $job->tries === 5;
        });
    }

    public function testQueuePropagatesArrayBackoffFromMethod(): void
    {
        $dispatcher = new Dispatcher;
        $queue = new QueueFake(new Container);

        $dispatcher->setQueueResolver(fn () => $queue);
        $dispatcher->listen('some.event', TestDispatcherWithBackoffMethod::class . '@handle');
        $dispatcher->dispatch('some.event', ['foo', 'bar']);

        $queue->assertPushed(
            CallQueuedListener::class,
            fn (CallQueuedListener $job): bool => $job->backoff === [1, 5, 10]
        );
    }

    public function testQueuePropagatesVariadicBackoffAttribute(): void
    {
        $dispatcher = new Dispatcher;
        $queue = new QueueFake(new Container);

        $dispatcher->setQueueResolver(fn () => $queue);
        $dispatcher->listen('some.event', TestDispatcherWithBackoffAttribute::class . '@handle');
        $dispatcher->dispatch('some.event', ['foo', 'bar']);

        $queue->assertPushed(
            CallQueuedListener::class,
            fn (CallQueuedListener $job): bool => $job->backoff === [1, 5, 10]
        );
    }

    public function testQueuePropagateMessageGroupProperty(): void
    {
        $d = new Dispatcher;

        $fakeQueue = new QueueFake(new Container);

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherWithMessageGroupProperty::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertPushed(CallQueuedListener::class, function ($job) {
            return $job->messageGroup === 'group-property';
        });
    }

    public function testQueuePropagateMessageGroupMethodOverProperty(): void
    {
        $d = new Dispatcher;

        $fakeQueue = new QueueFake(new Container);

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherWithMessageGroupMethod::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertPushed(CallQueuedListener::class, function ($job) {
            return $job->messageGroup === 'group-method';
        });
    }

    public function testQueuePropagateDeduplicationIdMethod(): void
    {
        $d = new Dispatcher;

        $fakeQueue = new QueueFake(new Container);

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherWithDeduplicationIdMethod::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertPushed(CallQueuedListener::class, function ($job) {
            $this->assertInstanceOf(SerializableClosure::class, $job->deduplicator);

            return is_callable($job->deduplicator) && call_user_func($job->deduplicator, '', null) === 'deduplication-id-method';
        });
    }

    public function testQueuePropagateDeduplicatorMethodOverDeduplicationIdMethod(): void
    {
        $d = new Dispatcher;

        $fakeQueue = new QueueFake(new Container);

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherWithDeduplicatorMethod::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertPushed(CallQueuedListener::class, function ($job) {
            $this->assertInstanceOf(SerializableClosure::class, $job->deduplicator);

            return is_callable($job->deduplicator) && call_user_func($job->deduplicator, '', null) === 'deduplicator-method';
        });
    }

    public function testQueuePropagateMiddleware(): void
    {
        $d = new Dispatcher;

        $fakeQueue = new QueueFake(new Container);

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherMiddleware::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertPushed(CallQueuedListener::class, function ($job) {
            return count($job->middleware) === 1
                && $job->middleware[0] instanceof TestMiddleware
                && $job->middleware[0]->a === 'foo'
                && $job->middleware[0]->b === 'bar';
        });
    }

    public function testDispatchesOnQueueDefinedWithEnum(): void
    {
        $d = new Dispatcher;

        $fakeQueue = new QueueFake(new Container);

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherViaQueueSupportsEnum::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertPushedOn('enumerated-queue', CallQueuedListener::class);
    }

    public function testQueuePropagatesShouldBeUnique(): void
    {
        $container = new Container;
        $d = new Dispatcher($container);

        $fakeQueue = new QueueFake($container);
        $cache = Double::for(Cache::class)->strict();
        $lock = Double::for(Lock::class)->strict();

        $container->instance(CacheManager::class, CoordinationCache::using($cache));

        $cache->expects('supportsLocks')->returns(true);
        $cache->allows('getName')->returns(null);
        $cache->expects('lock')->returns($lock);
        $lock->expects('get')->returns(true);
        $lock->expects('owner')->returns('unique-lock-owner');

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherShouldBeUnique::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertPushed(CallQueuedListener::class, function ($job) {
            return $job->shouldBeUnique === true
                && $job->shouldBeUniqueUntilProcessing === false
                && $job->uniqueId === 'unique-listener-id'
                && $job->uniqueFor === 60;
        });
    }

    public function testUniqueListenerNotQueuedWhenLockNotAcquired(): void
    {
        $container = new Container;
        $d = new Dispatcher($container);

        $fakeQueue = new QueueFake($container);
        $cache = Double::for(Cache::class)->strict();
        $lock = Double::for(Lock::class)->strict();

        $container->instance(CacheManager::class, CoordinationCache::using($cache));

        $cache->expects('supportsLocks')->returns(true);
        $cache->allows('getName')->returns(null);
        $cache->expects('lock')->returns($lock);
        $lock->expects('get')->returns(false);

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherShouldBeUnique::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertNothingPushed();
    }

    public function testUniqueJobSkippedEventIsDispatchedWhenUniqueListenerIsSkipped(): void
    {
        $container = new Container;
        $container->instance(CacheManager::class, CoordinationCache::using(new Repository(new ArrayStore)));

        $queue = new QueueFake($container);
        $dispatcher = new Dispatcher($container);
        $dispatcher->setQueueResolver(static fn (): QueueFake => $queue);

        $skipped = [];

        $dispatcher->listen(UniqueJobSkipped::class, function (UniqueJobSkipped $event) use (&$skipped): void {
            $this->assertInstanceOf(CallQueuedListener::class, $event->job);
            $this->assertSame(TestDispatcherShouldBeUnique::class, $event->job->class);
            $skipped[] = $event->job;
        });
        $dispatcher->listen(UniqueJobSkipped::class, TestDispatcherUniqueJobSkippedListener::class . '@handle');
        $dispatcher->listen('Hypervel\Queue\Events\*', TestDispatcherUniqueJobSkippedListener::class . '@handle');
        $dispatcher->listen('some.event', TestDispatcherShouldBeUnique::class . '@handle');

        $dispatcher->dispatch('some.event');
        $dispatcher->dispatch('some.event');
        $dispatcher->dispatch('some.event');

        $this->assertCount(2, $skipped);
        $queue->assertPushed(CallQueuedListener::class, 2);
    }

    public function testQueuePropagatesShouldBeUniqueUntilProcessing(): void
    {
        $container = new Container;
        $d = new Dispatcher($container);

        $fakeQueue = new QueueFake($container);
        $cache = Double::for(Cache::class)->strict();
        $lock = Double::for(Lock::class)->strict();

        $container->instance(CacheManager::class, CoordinationCache::using($cache));

        $cache->expects('supportsLocks')->returns(true);
        $cache->allows('getName')->returns(null);
        $cache->expects('lock')->returns($lock);
        $lock->expects('get')->returns(true);
        $lock->expects('owner')->returns('unique-lock-owner');

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherShouldBeUniqueUntilProcessing::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertPushed(CallQueuedListener::class, function ($job) {
            return $job->shouldBeUnique === true
                && $job->shouldBeUniqueUntilProcessing === true;
        });
    }

    public function testQueuePropagatesUniqueIdFromMethod(): void
    {
        $container = new Container;
        $d = new Dispatcher($container);

        $fakeQueue = new QueueFake($container);
        $cache = Double::for(Cache::class)->strict();
        $lock = Double::for(Lock::class)->strict();

        $container->instance(CacheManager::class, CoordinationCache::using($cache));

        $cache->expects('supportsLocks')->returns(true);
        $cache->allows('getName')->returns(null);
        $cache->expects('lock')->returns($lock);
        $lock->expects('get')->returns(true);
        $lock->expects('owner')->returns('unique-lock-owner');

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherUniqueIdFromMethod::class . '@handle');
        $d->dispatch('some.event', [['id' => 'event-123'], 'bar']);

        $fakeQueue->assertPushed(CallQueuedListener::class, function ($job) {
            return $job->uniqueId === 'unique-id-event-123';
        });
    }

    public function testUniqueLockKeyUsesListenerClassName(): void
    {
        $listener = new CallQueuedListener(TestDispatcherShouldBeUnique::class, 'handle', []);
        $listener->shouldBeUnique = true;
        $listener->uniqueId = 'test-id';

        $this->assertSame(TestDispatcherShouldBeUnique::class, $listener->displayName());
        $this->assertSame(
            'hypervel:queue:unique:' . hash('xxh128', TestDispatcherShouldBeUnique::class) . ':test-id',
            UniqueLock::getKey($listener)
        );
    }

    public function testUniqueLockIsAcquiredWithListenerClassName(): void
    {
        $container = new Container;
        $d = new Dispatcher($container);

        $fakeQueue = new QueueFake($container);
        $cache = Double::for(Cache::class)->strict();
        $lock = Double::for(Lock::class)->strict();

        $container->instance(CacheManager::class, CoordinationCache::using($cache));

        $expectedKey = 'hypervel:queue:unique:' . hash('xxh128', TestDispatcherShouldBeUnique::class) . ':unique-listener-id';

        $cache->expects('lock')
            ->with($expectedKey, 60)
            ->returns($lock);
        $cache->expects('supportsLocks')->returns(true);
        $cache->allows('getName')->returns(null);
        $lock->expects('get')->returns(true);
        $lock->expects('owner')->returns('unique-lock-owner');

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherShouldBeUnique::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertPushed(CallQueuedListener::class);
    }

    public function testUniqueViaUsesListenerCacheRepository(): void
    {
        $container = new Container;
        $d = new Dispatcher($container);

        $fakeQueue = new QueueFake($container);
        $defaultCache = Double::for(Cache::class)->strict();
        $uniqueCache = Double::for(Cache::class)->strict();
        $lock = Double::for(Lock::class)->strict();

        $container->instance(CacheManager::class, CoordinationCache::using($defaultCache));

        $defaultCache->expects('lock')->never();

        TestDispatcherShouldBeUniqueWithCustomCache::$cache = $uniqueCache;

        $expectedKey = 'hypervel:queue:unique:' . hash('xxh128', TestDispatcherShouldBeUniqueWithCustomCache::class) . ':unique-listener-id';

        $uniqueCache->expects('lock')
            ->with($expectedKey, 60)
            ->returns($lock);
        $uniqueCache->expects('supportsLocks')->returns(true);
        $uniqueCache->allows('getName')->returns(null);
        $lock->expects('get')->returns(true);
        $lock->expects('owner')->returns('unique-lock-owner');

        $d->setQueueResolver(function () use ($fakeQueue) {
            return $fakeQueue;
        });

        $d->listen('some.event', TestDispatcherShouldBeUniqueWithCustomCache::class . '@handle');
        $d->dispatch('some.event', ['foo', 'bar']);

        $fakeQueue->assertPushed(CallQueuedListener::class);
    }

    public function testUniqueLockIsReleasedOnProcessingWithListenerClassName(): void
    {
        $container = new Container;
        $cache = Double::for(Cache::class)->strict();
        $lock = Double::for(Lock::class)->strict();

        $container->instance(CacheManager::class, CoordinationCache::using($cache));
        $container->instance(BusDispatcher::class, new BusDispatcher($container));

        $listener = new CallQueuedListener(TestDispatcherShouldBeUnique::class, 'handle', ['foo', 'bar']);
        $listener->shouldBeUnique = true;
        $listener->uniqueId = 'unique-listener-id';
        $listener->uniqueFor = 60;

        $expectedKey = 'hypervel:queue:unique:' . hash('xxh128', TestDispatcherShouldBeUnique::class) . ':unique-listener-id';

        $cache->expects('lock')
            ->with($expectedKey)
            ->returns($lock);
        $lock->expects('forceRelease');

        $job = new FakeJob;

        $handler = new CallQueuedHandler(new BusDispatcher($container), $container);
        $handler->call($job, ['command' => serialize($listener)]);

        $this->assertTrue($job->isDeleted());
    }

    public function testUniqueUntilProcessingLockIsReleasedBeforeHandling(): void
    {
        $container = new Container;
        $cache = new Repository(new ArrayStore);
        $expectedKey = 'hypervel:queue:unique:' . hash('xxh128', TestDispatcherShouldBeUniqueUntilProcessing::class) . ':until-processing-id';

        $container->instance(CacheManager::class, CoordinationCache::using($cache));
        $container->instance(BusDispatcher::class, new BusDispatcher($container));

        TestDispatcherShouldBeUniqueUntilProcessing::$lockReleasedBeforeHandling = null;
        TestDispatcherShouldBeUniqueUntilProcessing::$cache = $cache;
        TestDispatcherShouldBeUniqueUntilProcessing::$expectedLockKey = $expectedKey;

        $listener = new CallQueuedListener(TestDispatcherShouldBeUniqueUntilProcessing::class, 'handle', ['foo', 'bar']);
        $listener->shouldBeUnique = true;
        $listener->shouldBeUniqueUntilProcessing = true;
        $listener->uniqueId = 'until-processing-id';

        $this->assertTrue($cache->lock($expectedKey, 10)->get());

        $job = new FakeJob;

        $handler = new CallQueuedHandler(new BusDispatcher($container), $container);
        $handler->call($job, ['command' => serialize($listener)]);

        $this->assertTrue($job->isDeleted());
        $this->assertTrue(TestDispatcherShouldBeUniqueUntilProcessing::$lockReleasedBeforeHandling);

        // A replacement dispatch's lock must survive the first listener's cleanup.
        $this->assertFalse($cache->lock($expectedKey)->get());
    }

    public function testQueuePropagatesDebounceOptions(): void
    {
        $container = new Container;
        $dispatcher = new Dispatcher($container);
        $queue = new QueueFake($container);
        $cache = new Repository(new ArrayStore);

        $container->instance(CacheManager::class, CoordinationCache::using($cache));
        $dispatcher->setQueueResolver(fn () => $queue);

        $dispatcher->listen('some.event', TestDispatcherDebouncedHandler::class . '@handle');
        $dispatcher->dispatch('some.event', [['id' => 'event-123'], 'bar']);

        $expectedKey = 'hypervel:queue:debounce:' . hash('xxh128', TestDispatcherDebouncedHandler::class) . ':event-123';

        $queue->assertPushed(CallQueuedListener::class, function (CallQueuedListener $job) use ($cache, $expectedKey): bool {
            return $job->debounceId() === 'event-123'
                && $job->debounceOwner !== ''
                && $cache->get($expectedKey) === $job->debounceOwner;
        });

        $this->assertSame(1, $queue->delayedSize());
    }

    public function testExplicitListenerDelayTakesPrecedenceOverDebounceDelay(): void
    {
        $container = new Container;
        $dispatcher = new Dispatcher($container);
        $factory = Double::for(QueueFactory::class)->strict();
        $queue = Double::for(Queue::class)->strict();
        $cache = new Repository(new ArrayStore);

        $container->instance(CacheManager::class, CoordinationCache::using($cache));

        $factory->expects('connection')->with(null)->returns($queue);
        $queue->expects('laterOn')->with(null, 20, Argument::satisfies(function (CallQueuedListener $job) use ($cache): bool {
            $expectedKey = 'hypervel:queue:debounce:' . hash('xxh128', TestDispatcherDebouncedHandlerWithDelay::class) . ':event-123';

            return $job->debounceOwner !== ''
                && $cache->get($expectedKey) === $job->debounceOwner;
        }));

        $dispatcher->setQueueResolver(fn () => $factory);
        $dispatcher->listen('some.event', TestDispatcherDebouncedHandlerWithDelay::class . '@handle');
        $dispatcher->dispatch('some.event', [['id' => 'event-123'], 'bar']);
    }

    public function testDebouncedListenerMaxWaitForcesImmediateExecution(): void
    {
        CarbonImmutable::setTestNow('2026-01-01 00:00:00');

        $container = new Container;
        $dispatcher = new Dispatcher($container);
        $factory = Double::for(QueueFactory::class)->strict();
        $queue = Double::for(Queue::class)->strict();
        $cache = new Repository(new ArrayStore);

        $container->instance(CacheManager::class, CoordinationCache::using($cache));

        $factory->expects('connection')->times(2)->with(null)->returns($queue);
        $queue->expects('laterOn')->with(null, 30, Argument::satisfies(function (CallQueuedListener $job): bool {
            DispatchLockContext::accept($job);

            return true;
        }))->ordered();
        $queue->expects('laterOn')->with(null, 0, Argument::satisfies(function (CallQueuedListener $job): bool {
            DispatchLockContext::accept($job);

            return true;
        }))->ordered();

        $dispatcher->setQueueResolver(fn () => $factory);
        $dispatcher->listen('some.event', TestDispatcherDebouncedHandlerWithMaxWait::class . '@handle');
        $dispatcher->dispatch('some.event', [['id' => 'event-123'], 'bar']);

        $expectedKey = 'hypervel:queue:debounce:' . hash('xxh128', TestDispatcherDebouncedHandlerWithMaxWait::class) . ':event-123';
        $this->assertSame(CarbonImmutable::now()->getTimestamp(), $cache->get($expectedKey . ':first_dispatched_at'));

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(60));

        $dispatcher->dispatch('some.event', [['id' => 'event-123'], 'bar']);
    }

    public function testDebounceViaUsesListenerCacheRepository(): void
    {
        $container = new Container;
        $dispatcher = new Dispatcher($container);
        $queue = new QueueFake($container);
        $defaultCache = new Repository(new ArrayStore);
        $debounceCache = new Repository(new ArrayStore);

        $container->instance(CacheManager::class, CoordinationCache::using($defaultCache));
        Container::setInstance($container);
        TestDispatcherDebouncedHandlerWithCustomCache::$cache = ['event-123' => $debounceCache];

        $dispatcher->setQueueResolver(fn () => $queue);
        $dispatcher->listen('some.event', TestDispatcherDebouncedHandlerWithCustomCache::class . '@handle');
        $dispatcher->dispatch('some.event', [['id' => 'event-123'], 'bar']);

        $job = $queue->pushed(CallQueuedListener::class)->first();

        $this->assertInstanceOf(CallQueuedListener::class, $job);
        $this->assertNull($defaultCache->get(DebounceLock::getKey($job)));
        $this->assertSame($job->debounceOwner, $debounceCache->get(DebounceLock::getKey($job)));
    }

    public function testDebouncedListenerCannotAlsoBeUnique(): void
    {
        $container = new Container;
        $dispatcher = new Dispatcher($container);
        $queue = new QueueFake($container);
        $cache = Double::for(Cache::class)->strict();

        $cache->expects('put')->never();
        $cache->expects('lock')->never();

        $container->instance(CacheManager::class, CoordinationCache::using($cache));
        $dispatcher->setQueueResolver(fn () => $queue);
        $dispatcher->listen('some.event', TestDispatcherDebouncedAndUniqueHandler::class . '@handle');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('A debounced listener cannot also implement ShouldBeUnique.');

        $dispatcher->dispatch('some.event', [['id' => 'event-123'], 'bar']);
    }

    public function testUniqueListenerLockIsReleasedWhenQueueResolutionFails(): void
    {
        $container = new Container;
        $dispatcher = new Dispatcher($container);
        $factory = Double::for(QueueFactory::class)->strict();
        $cache = new Repository(new ArrayStore);
        $failure = new Exception('Queue unavailable.');
        $lockKey = 'hypervel:queue:unique:' . hash('xxh128', TestDispatcherShouldBeUnique::class) . ':unique-listener-id';

        $container->instance(CacheManager::class, CoordinationCache::using($cache));
        $factory->expects('connection')->throws($failure);
        $dispatcher->setQueueResolver(fn () => $factory);
        $dispatcher->listen('some.event', TestDispatcherShouldBeUnique::class . '@handle');

        try {
            $dispatcher->dispatch('some.event', ['foo', 'bar']);

            $this->fail('Expected queue resolution to fail.');
        } catch (Exception $exception) {
            $this->assertSame($failure, $exception);
        }

        $replacement = $cache->lock($lockKey, 10);
        $this->assertTrue($replacement->get());
        $replacement->forceRelease();
    }

    public function testDebouncedListenerPublicationFailureReleasesItsOwnership(): void
    {
        $container = new Container;
        $dispatcher = new Dispatcher($container);
        $factory = Double::for(QueueFactory::class)->strict();
        $queue = Double::for(Queue::class)->strict();
        $cache = new Repository(new ArrayStore);
        $failure = new Exception('Queue unavailable.');
        $lockKey = 'hypervel:queue:debounce:' . hash('xxh128', TestDispatcherDebouncedHandlerWithMaxWait::class) . ':event-123';

        $container->instance(CacheManager::class, CoordinationCache::using($cache));
        $factory->expects('connection')->with(null)->returns($queue);
        $queue->expects('laterOn')->throws($failure);
        $dispatcher->setQueueResolver(fn () => $factory);
        $dispatcher->listen('some.event', TestDispatcherDebouncedHandlerWithMaxWait::class . '@handle');

        try {
            $dispatcher->dispatch('some.event', [['id' => 'event-123'], 'bar']);

            $this->fail('Expected queue publication to fail.');
        } catch (Exception $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertNull($cache->get($lockKey));
        $this->assertNull($cache->get($lockKey . ':first_dispatched_at'));
    }
}

class TestDispatcherQueuedHandler implements ShouldQueue
{
    public function handle()
    {
    }
}

class ListenerWithPromotedCommitOption extends TestDispatcherQueuedHandler
{
    public function __construct(public ?bool $afterCommit = null)
    {
    }
}

class QueueOnNullListener extends TestDispatcherQueuedHandler
{
    /**
     * Queue only an explicitly cleared value.
     */
    public function shouldQueue(?string $value = 'unchanged'): bool
    {
        return $value === null;
    }

    /**
     * Choose the connection for the supplied value.
     */
    public function viaConnection(?string $value): string
    {
        return $value ?? 'redis';
    }

    /**
     * Choose the queue for the supplied value.
     */
    public function viaQueue(?string $value): string
    {
        return $value ?? 'cleared';
    }

    /**
     * Delay processing when a value is present.
     */
    public function withDelay(?string $value): int
    {
        return $value === null ? 0 : 10;
    }
}

enum QueuedEvent
{
    case Created;
}

class TestDispatcherConnectionQueuedHandler implements ShouldQueue
{
    public string $connection = 'redis';

    public int $delay = 10;

    public string $queue = 'my_queue';

    public function handle()
    {
    }
}

class TestDispatcherGetQueue implements ShouldQueue
{
    public string $queue = 'my_queue';

    public function handle()
    {
    }

    public function viaQueue()
    {
        return 'some_other_queue';
    }
}

class TestDispatcherGetConnection implements ShouldQueue
{
    public string $connection = 'my_connection';

    public function handle()
    {
    }

    public function viaConnection()
    {
        return 'some_other_connection';
    }
}

class TestDispatcherGetEnumQueueAndConnection implements ShouldQueue
{
    public function handle(): void
    {
    }

    public function viaConnection(): QueuedConnectionIdentifier
    {
        return QueuedConnectionIdentifier::Zero;
    }

    public function viaQueue(): QueuedQueueIdentifier
    {
        return QueuedQueueIdentifier::Primary;
    }
}

enum QueuedConnectionIdentifier: int
{
    case Zero = 0;
}

enum QueuedQueueIdentifier: int
{
    case Primary = 1;
}

class TestDispatcherGetDelay implements ShouldQueue
{
    public int $delay = 10;

    public function handle()
    {
    }

    public function withDelay()
    {
        return 20;
    }
}

#[Delay(30)]
class TestDispatcherGetDelayFromAttribute implements ShouldQueue
{
    public function handle(): void
    {
    }
}

#[Delay(30)]
class TestDispatcherGetDelayMethodOverridesAttribute implements ShouldQueue
{
    public function handle(): void
    {
    }

    public function withDelay(): int
    {
        return 20;
    }
}

#[CountCrashesAsExceptions]
class TestDispatcherCountCrashesAsExceptionsAttribute implements ShouldQueue
{
    /**
     * Handle the queued event.
     */
    public function handle(): void
    {
    }
}

class TestDispatcherCountCrashesAsExceptionsProperty implements ShouldQueue
{
    public bool $countCrashesAsExceptions = true;

    /**
     * Handle the queued event.
     */
    public function handle(): void
    {
    }
}

class TestDispatcherOptions implements ShouldQueue
{
    public int $maxExceptions = 1;

    /**
     * Get the retry deadline.
     */
    public function retryUntil(): CarbonInterface
    {
        return now()->addHour();
    }

    /**
     * Get the maximum number of attempts.
     */
    public function tries(): int
    {
        return 5;
    }

    /**
     * Handle the event.
     */
    public function handle(): void
    {
    }
}

class TestDispatcherWithBackoffMethod implements ShouldQueue
{
    public function backoff(): array
    {
        return [1, 5, 10];
    }

    public function handle(): void
    {
    }
}

#[Backoff(1, 5, 10)]
class TestDispatcherWithBackoffAttribute implements ShouldQueue
{
    public function handle(): void
    {
    }
}

class TestDispatcherWithMessageGroupProperty implements ShouldQueue
{
    public string $messageGroup = 'group-property';

    public function handle()
    {
    }
}

class TestDispatcherWithMessageGroupMethod implements ShouldQueue
{
    public string $messageGroup = 'group-property';

    public function handle()
    {
    }

    public function messageGroup($event)
    {
        return 'group-method';
    }
}

class TestDispatcherWithDeduplicationIdMethod implements ShouldQueue
{
    public function handle()
    {
    }

    public function deduplicationId($payload, $queue)
    {
        return 'deduplication-id-method';
    }
}

class TestDispatcherWithDeduplicatorMethod implements ShouldQueue
{
    public function handle()
    {
    }

    public function deduplicationId($payload, $queue)
    {
        return 'deduplication-id-method';
    }

    public function deduplicator($event)
    {
        return fn ($payload, $queue) => 'deduplicator-method';
    }
}

class TestDispatcherMiddleware implements ShouldQueue
{
    public function middleware($a, $b)
    {
        return [new TestMiddleware($a, $b)];
    }

    public function handle($a, $b)
    {
    }
}

class TestMiddleware
{
    public function __construct(
        public mixed $a,
        public mixed $b,
    ) {
    }

    public function handle($job, $next)
    {
        $next($job);
    }
}

class TestDispatcherGetConnectionDynamically implements ShouldQueue
{
    public function handle()
    {
    }

    public function viaConnection($event)
    {
        if ($event['shouldUseRedisConnection']) {
            return 'redis';
        }

        return 'sqs';
    }
}

class TestDispatcherGetQueueDynamically implements ShouldQueue
{
    public string $queue = 'my_queue';

    public function handle()
    {
    }

    public function viaQueue($event)
    {
        if ($event['useHighPriorityQueue']) {
            return 'p0';
        }

        return 'p99';
    }
}

class TestDispatcherGetDelayDynamically implements ShouldQueue
{
    public int $delay = 10;

    public function handle()
    {
    }

    public function withDelay($event)
    {
        if ($event['useHighDelay']) {
            return 60;
        }

        return 20;
    }
}

enum TestQueueType: string
{
    case EnumeratedQueue = 'enumerated-queue';
}

class TestDispatcherViaQueueSupportsEnum implements ShouldQueue
{
    public function viaQueue()
    {
        return TestQueueType::EnumeratedQueue;
    }
}

class TestDispatcherQueueRoutes implements ShouldQueue
{
    public function handle()
    {
    }
}

class TestDispatcherForwardedQueue implements ShouldQueue
{
    public string $queue = 'reports';

    /**
     * Handle the queued event.
     */
    public function handle(): void
    {
    }
}

class TestDispatcherShouldBeUnique implements ShouldQueue, ShouldBeUnique
{
    public string $uniqueId = 'unique-listener-id';

    public int $uniqueFor = 60;

    public function handle()
    {
    }
}

class TestDispatcherUniqueJobSkippedListener extends TestDispatcherShouldBeUnique
{
}

class TestDispatcherShouldBeUniqueUntilProcessing implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use InteractsWithQueue;

    public static ?bool $lockReleasedBeforeHandling = null;

    public static ?Cache $cache = null;

    public static string $expectedLockKey = '';

    /**
     * Attempt to acquire the unique lock during handling.
     */
    public function handle(): void
    {
        static::$lockReleasedBeforeHandling = static::$cache->lock(static::$expectedLockKey, 10)->get();
    }
}

class TestDispatcherUniqueIdFromMethod implements ShouldQueue, ShouldBeUnique
{
    public function handle()
    {
    }

    public function uniqueId($event)
    {
        return 'unique-id-' . $event['id'];
    }
}

class TestDispatcherShouldBeUniqueWithCustomCache implements ShouldQueue, ShouldBeUnique
{
    public static ?Cache $cache = null;

    public function handle()
    {
    }

    public function uniqueId()
    {
        return 'unique-listener-id';
    }

    public function uniqueFor()
    {
        return 60;
    }

    public function uniqueVia(): Cache
    {
        return static::$cache;
    }
}

#[DebounceFor(30)]
class TestDispatcherDebouncedHandler implements ShouldQueue
{
    public function debounceId(array $event): string
    {
        return $event['id'];
    }

    public function handle(): void
    {
    }
}

#[DebounceFor(30)]
class TestDispatcherDebouncedHandlerWithDelay implements ShouldQueue
{
    public string $debounceId = 'event-123';

    public function withDelay(): int
    {
        return 20;
    }

    public function handle(): void
    {
    }
}

#[DebounceFor(30, maxWait: 60)]
class TestDispatcherDebouncedHandlerWithMaxWait implements ShouldQueue
{
    public function debounceId(array $event): string
    {
        return $event['id'];
    }

    public function handle(): void
    {
    }
}

#[DebounceFor(30)]
class TestDispatcherDebouncedHandlerWithCustomCache implements ShouldQueue
{
    /** @var array<string, Cache> */
    public static array $cache = [];

    public function debounceId(array $event): string
    {
        return $event['id'];
    }

    public function debounceVia(array $event): Cache
    {
        return static::$cache[$event['id']];
    }

    public function handle(): void
    {
    }
}

#[DebounceFor(30)]
class TestDispatcherDebouncedAndUniqueHandler implements ShouldQueue, ShouldBeUnique
{
    public function debounceId(array $event): string
    {
        return $event['id'];
    }

    public function handle(): void
    {
    }
}
