<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Broadcasting;

use Ably\AblyRest;
use Ably\PubSub\Server as AblyServer;
use Closure;
use Exception;
use Hypervel\Broadcasting\Broadcasters\Ably2Broadcaster;
use Hypervel\Broadcasting\Broadcasters\AblyBroadcaster;
use Hypervel\Broadcasting\Broadcasters\Broadcaster as BaseBroadcaster;
use Hypervel\Broadcasting\Broadcasters\MercureBroadcaster;
use Hypervel\Broadcasting\Broadcasters\PusherBroadcaster;
use Hypervel\Broadcasting\Broadcasters\RedisBroadcaster;
use Hypervel\Broadcasting\BroadcastEvent;
use Hypervel\Broadcasting\BroadcastManager;
use Hypervel\Broadcasting\BroadcastPoolProxy;
use Hypervel\Broadcasting\Channel;
use Hypervel\Broadcasting\Mercure\Hub as MercureHub;
use Hypervel\Broadcasting\UniqueBroadcastEvent;
use Hypervel\Bus\DispatchLockContext;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Broadcasting\Broadcaster;
use Hypervel\Contracts\Broadcasting\Factory as BroadcastingFactory;
use Hypervel\Contracts\Broadcasting\ShouldBeUnique;
use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Contracts\Broadcasting\ShouldBroadcastNow;
use Hypervel\Contracts\Broadcasting\ShouldRescue;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Cache\Store as CacheStore;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcher;
use Hypervel\Contracts\ObjectPool\Factory as PoolFactory;
use Hypervel\Contracts\Queue\Factory as QueueFactory;
use Hypervel\Contracts\Queue\ShouldQueueViaOutbox;
use Hypervel\Contracts\Redis\Factory as Redis;
use Hypervel\Contracts\Routing\UrlGenerator as UrlGeneratorContract;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Events\Dispatcher;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Http\Middleware\PreventRequestForgery;
use Hypervel\Http\Request;
use Hypervel\ObjectPool\PoolManager;
use Hypervel\Queue\Attributes\UniqueFor;
use Hypervel\Queue\Events\UniqueJobSkipped;
use Hypervel\Queue\FailoverQueue;
use Hypervel\Queue\QueueManager;
use Hypervel\Queue\SyncQueue;
use Hypervel\Routing\RouteCollection;
use Hypervel\Routing\Router;
use Hypervel\Routing\UrlGenerator;
use Hypervel\Support\Facades\Broadcast;
use Hypervel\Support\Facades\Bus;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Queue;
use Hypervel\Support\Testing\Fakes\QueueFake;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Broadcasting\Fixtures\RedisBroadcasterConnection;
use Hypervel\Tests\Concerns\InteractsWithExceptionTraces;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Pusher\Pusher;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Mercure\Exception\InvalidArgumentException as MercureInvalidArgumentException;
use Throwable;

use function array_key_first;
use function array_merge;
use function base64_decode;
use function base64_encode;
use function explode;
use function hash;
use function hash_hmac;
use function json_decode;
use function random_bytes;
use function rtrim;
use function str_repeat;
use function str_starts_with;
use function strtr;

class BroadcastManagerTest extends TestCase
{
    use InteractsWithExceptionTraces;
    use VerifiesDoubles;

    public function testEventCanBeBroadcastNow(): void
    {
        Bus::fake();
        Queue::fake();

        Broadcast::queue(new TestEventNow);

        Bus::assertDispatched(BroadcastEvent::class);
        Queue::assertNotPushed(BroadcastEvent::class);
    }

    public function testEnumEventCanBeBroadcastNowWithoutCloning(): void
    {
        Bus::fake();
        Queue::fake();

        Broadcast::queue(TestEventNowEnum::Created);

        Bus::assertDispatched(
            BroadcastEvent::class,
            static fn (BroadcastEvent $job): bool => $job->event === TestEventNowEnum::Created,
        );
        Queue::assertNotPushed(BroadcastEvent::class);
    }

    public function testEventsCanBeBroadcast(): void
    {
        Bus::fake();
        Queue::fake();

        Broadcast::queue(new TestEvent);

        Bus::assertNotDispatched(BroadcastEvent::class);
        Queue::assertPushed(BroadcastEvent::class);
    }

    public function testEnumEventCanBeQueuedWithoutCloning(): void
    {
        Bus::fake();
        Queue::fake();

        Broadcast::queue(TestEventEnum::Created);

        Bus::assertNotDispatched(BroadcastEvent::class);
        Queue::assertPushed(
            BroadcastEvent::class,
            static fn (BroadcastEvent $job): bool => $job->event === TestEventEnum::Created,
        );
    }

    public function testQueuedOrdinaryEventIsClonedOnce(): void
    {
        Bus::fake();
        Queue::fake();
        CloneCountingBroadcastEvent::$clones = 0;
        $event = new CloneCountingBroadcastEvent;

        Broadcast::queue($event);

        Queue::assertPushed(
            BroadcastEvent::class,
            static fn (BroadcastEvent $job): bool => $job->event !== $event,
        );
        $this->assertSame(1, CloneCountingBroadcastEvent::$clones);
    }

    public function testEventsCanBeBroadcastUsingQueueRoutes(): void
    {
        Bus::fake();
        // QueueFake ignores connection names, so verify selection separately from its push assertions.
        $queue = Double::for(new QueueFake($this->app))->passthru();
        $queue->expects('connection')->with('broadcast-connection')->returns($queue);
        Queue::swap($queue);

        Queue::route(TestEvent::class, 'broadcast-queue', 'broadcast-connection');

        Broadcast::queue(new TestEvent);
        Bus::assertNotDispatched(BroadcastEvent::class);
        Queue::assertPushedOn('broadcast-queue', BroadcastEvent::class);
    }

    public function testEventsCanBeBroadcastWhenForwardingQueue(): void
    {
        Bus::fake();
        $queue = Double::for(new QueueFake($this->app))->passthru();
        $queue->expects('connection')->with('broadcast-connection')->returns($queue);
        Queue::swap($queue);

        Queue::forward('broadcast-queue', 'events', 'broadcast-connection');

        Broadcast::queue(new TestForwardedEvent);
        Bus::assertNotDispatched(BroadcastEvent::class);
        Queue::assertPushedOn('broadcast-queue', BroadcastEvent::class);
    }

    #[TestWith([null, 'cloud'])]
    #[TestWith(['explicit', 'explicit'])]
    public function testForwardedConnectionUsesTheBroadcastQueue(?string $connection, string $expectedConnection): void
    {
        $queue = Double::for(new QueueFake($this->app))->passthru();
        $queue->expects('connection')->with($expectedConnection)->returns($queue);
        Queue::swap($queue);
        Queue::forward('broadcast-queue', 'unused', 'wrong-connection');
        Queue::forward('updates', 'events', 'cloud');
        $event = new class extends TestForwardedEvent {
            public ?string $connection = null;

            /**
             * Select the queue used to broadcast this event.
             */
            public function broadcastQueue(): string
            {
                return 'updates';
            }
        };
        $event->connection = $connection;

        Broadcast::queue($event);

        Queue::assertPushedOn('updates', BroadcastEvent::class);
    }

    public function testEventsCanBeRescued(): void
    {
        Bus::fake();
        Queue::fake();

        Broadcast::queue(new TestEventRescue);

        Bus::assertNotDispatched(BroadcastEvent::class);
        Queue::assertPushed(BroadcastEvent::class);
    }

    public function testNowEventsCanBeRescued(): void
    {
        Bus::fake();
        Queue::fake();

        Broadcast::queue(new TestEventNowRescue);

        Bus::assertDispatched(BroadcastEvent::class);
        Queue::assertNotPushed(BroadcastEvent::class);
    }

    public function testUniqueEventsCanBeBroadcast(): void
    {
        Bus::fake();
        Queue::fake();

        $lockKey = 'hypervel:queue:unique:' . hash('xxh128', TestEventUnique::class) . ':';
        $lock = Double::for(Lock::class)->strict();
        $lock->expects('get')->returns(true);
        $lock->expects('owner')->returns('unique-lock-owner');
        $store = Double::for(CacheStore::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $store->allows('lock')->with($lockKey, 0, null)->returns($lock);
        $cache = new CacheRepository($store);
        $this->app->singleton(Cache::class, fn () => $cache);

        Broadcast::queue(new TestEventUnique);

        Bus::assertNotDispatched(UniqueBroadcastEvent::class);
        Queue::assertPushed(UniqueBroadcastEvent::class);
    }

    public function testUniqueEnumEventCanBeQueuedWithoutCloning(): void
    {
        Bus::fake();
        Queue::fake();

        $lockKey = 'hypervel:queue:unique:' . hash('xxh128', TestEventUniqueEnum::class) . ':';
        $lock = Double::for(Lock::class)->strict();
        $lock->expects('get')->returns(true);
        $lock->expects('owner')->returns('unique-lock-owner');
        $store = Double::for(CacheStore::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $store->allows('lock')->with($lockKey, 0, null)->returns($lock);
        $cache = new CacheRepository($store);
        $this->app->singleton(Cache::class, fn () => $cache);

        Broadcast::queue(TestEventUniqueEnum::Created);

        Queue::assertPushed(
            UniqueBroadcastEvent::class,
            static fn (UniqueBroadcastEvent $job): bool => $job->event === TestEventUniqueEnum::Created,
        );
    }

    public function testUniqueEventConstructsOnlyTheSelectedWrapper(): void
    {
        Bus::fake();
        Queue::fake();
        CloneCountingUniqueBroadcastEvent::$clones = 0;

        $lockKey = 'hypervel:queue:unique:' . hash('xxh128', CloneCountingUniqueBroadcastEvent::class) . ':';
        $lock = Double::for(Lock::class)->strict();
        $lock->expects('get')->returns(true);
        $lock->expects('owner')->returns('unique-lock-owner');
        $store = Double::for(CacheStore::class, LockProvider::class)->strict();
        $store->allows('supportsLocks')->returns(true);
        $store->allows('lock')->with($lockKey, 0, null)->returns($lock);
        $cache = new CacheRepository($store);
        $this->app->singleton(Cache::class, fn () => $cache);

        Broadcast::queue(new CloneCountingUniqueBroadcastEvent);

        Queue::assertPushed(UniqueBroadcastEvent::class);
        $this->assertSame(1, CloneCountingUniqueBroadcastEvent::$clones);
    }

    public function testUniqueEventsCanBeBroadcastWithUniqueIdFromProperty(): void
    {
        Bus::fake();
        Queue::fake();

        Broadcast::queue(new TestEventUniqueWithIdProperty);

        Bus::assertNotDispatched(UniqueBroadcastEvent::class);
        Queue::assertPushed(UniqueBroadcastEvent::class);

        $lockKey = 'hypervel:queue:unique:' . hash('xxh128', TestEventUniqueWithIdProperty::class) . ':unique-id-property';
        $this->assertFalse($this->app->get(Cache::class)->lock($lockKey, 10)->get());
    }

    public function testUniqueEventsCanBeBroadcastWithUniqueIdFromMethod(): void
    {
        Bus::fake();
        Queue::fake();

        Broadcast::queue(new TestEventUniqueWithIdMethod);

        Bus::assertNotDispatched(UniqueBroadcastEvent::class);
        Queue::assertPushed(UniqueBroadcastEvent::class);

        $lockKey = 'hypervel:queue:unique:' . hash('xxh128', TestEventUniqueWithIdMethod::class) . ':unique-id-method';
        $this->assertFalse($this->app->get(Cache::class)->lock($lockKey, 10)->get());
    }

    public function testUniqueEventsUseInheritedUniqueForAttribute(): void
    {
        Queue::fake();

        Broadcast::queue(new TestEventUniqueWithInheritedUniqueFor);
        Broadcast::queue(new TestEventUniqueWithInheritedUniqueFor);

        Queue::assertPushed(UniqueBroadcastEvent::class, 1);

        $this->travel(60)->seconds();

        Broadcast::queue(new TestEventUniqueWithInheritedUniqueFor);

        Queue::assertPushed(UniqueBroadcastEvent::class, 2);
    }

    public function testUniqueEventsEmitUniqueJobSkippedEventWhenLockNotAcquired(): void
    {
        Queue::fake();

        $skipped = [];

        Event::listen(UniqueJobSkipped::class, function (UniqueJobSkipped $event) use (&$skipped): void {
            $skipped[] = $event->job;
        });

        Broadcast::queue(new TestEventUnique);

        $this->assertSame([], $skipped);

        Broadcast::queue(new TestEventUnique);

        Queue::assertPushed(UniqueBroadcastEvent::class, 1);
        $this->assertCount(1, $skipped);
        $this->assertInstanceOf(UniqueBroadcastEvent::class, $skipped[0]);
        $this->assertInstanceOf(TestEventUnique::class, $skipped[0]->event);
    }

    #[TestWith(['lock', true], 'rescued lock failure')]
    #[TestWith(['lock', false], 'ordinary lock failure')]
    #[TestWith(['listener', true], 'rescued skip-listener failure')]
    #[TestWith(['listener', false], 'ordinary skip-listener failure')]
    #[TestWith(['listener', true, true], 'skip listener propagates chained cancellation')]
    public function testUniqueBroadcastPreparationHonorsRescue(string $phase, bool $rescued, bool $cancellation = false): void
    {
        Queue::fake();

        $failure = new RuntimeException('Broadcast preparation failed.', previous: $cancellation ? new CanceledException : null);
        $event = $rescued ? new TestEventUniqueRescue : new TestEventUnique;
        $handler = Double::for(ExceptionHandler::class)->strict();
        $this->app->instance(ExceptionHandler::class, $handler);

        if ($rescued && ! $cancellation) {
            $handler->expects('report')->with(Argument::same($failure), []);
        } else {
            $handler->expects('report')->never();
        }

        if ($phase === 'lock') {
            $store = Double::for(new ArrayStore)->passthru();
            $store->expects('lock')->throws($failure);
            $this->app->instance(Cache::class, new CacheRepository($store));
        } else {
            Broadcast::queue($event);
            Event::listen(UniqueJobSkipped::class, static fn () => throw $failure);
        }

        $caught = null;

        try {
            Broadcast::queue($event);
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($rescued && ! $cancellation ? null : $failure, $caught);
        Queue::assertPushed(UniqueBroadcastEvent::class, $phase === 'lock' ? 0 : 1);
    }

    public function testUniqueForAttributeDoesNotMakeEventsUniqueWithoutTheContract(): void
    {
        Queue::fake();

        Broadcast::queue(new TestEventWithUniqueForAttribute);
        Broadcast::queue(new TestEventWithUniqueForAttribute);

        Queue::assertPushed(BroadcastEvent::class, 2);
        Queue::assertNotPushed(UniqueBroadcastEvent::class);
    }

    public function testUniqueEventLockIsReleasedWhenQueueResolutionFails(): void
    {
        $cache = new CacheRepository(new ArrayStore);
        $queue = Double::for(QueueFactory::class)->strict();
        $failure = new Exception('Queue unavailable.');
        $lockKey = 'hypervel:queue:unique:' . hash('xxh128', TestEventUnique::class) . ':';

        $this->app->instance(Cache::class, $cache);
        $this->app->instance(QueueFactory::class, $queue);
        $queue->expects('connection')->throws($failure);

        try {
            Broadcast::queue(new TestEventUnique);

            $this->fail('Expected queue resolution to fail.');
        } catch (Exception $exception) {
            $this->assertSame($failure, $exception);
        }

        $replacement = $cache->lock($lockKey, 10);
        $this->assertTrue($replacement->get());
        $replacement->forceRelease();
    }

    public function testRescuedUniqueEventPublicationFailureReleasesItsLock(): void
    {
        $cache = new CacheRepository(new ArrayStore);
        $queue = Double::for(QueueFactory::class)->strict();
        $lockKey = 'hypervel:queue:unique:' . hash('xxh128', TestEventUniqueRescue::class) . ':';

        $this->app->instance(Cache::class, $cache);
        $this->app->instance(QueueFactory::class, $queue);
        $queue->expects('connection')->throws(new Exception('Queue unavailable.'));

        Broadcast::queue(new TestEventUniqueRescue);

        $replacement = $cache->lock($lockKey, 10);
        $this->assertTrue($replacement->get());
        $replacement->forceRelease();
    }

    #[TestWith(['event'])]
    #[TestWith(['connection'])]
    #[TestWith(['failover'])]
    #[TestWith(['failover child'])]
    #[TestWith(['cancellation'])]
    #[TestWith(['rollback'])]
    public function testDeferredQueueFailuresHonorBroadcastRescueAndReleaseLocks(string $mode): void
    {
        config(['cache.default' => 'array', 'broadcasting.default' => 'log']);
        $failure = $mode === 'cancellation' ? new CanceledException : new RuntimeException('Queue unavailable.');
        $handler = Double::for(ExceptionHandler::class)->strict();
        if ($mode === 'cancellation') {
            $handler->expects('report')->never();
        } else {
            $handler->expects('report')->with(Argument::same($failure), []);
        }
        $this->app->instance(ExceptionHandler::class, $handler);

        if ($mode === 'rollback') {
            DispatchLockContext::captureReleaseContextUsing(static fn () => static function (Closure $release) use ($failure): void {
                $release();
                throw $failure;
            });
        }

        $transactions = new DatabaseTransactionsManager;
        $this->app->instance('db.transactions', $transactions);
        $queue = new TestFailingDeferredBroadcastQueue($failure, $mode !== 'event');
        $queue->setContainer($this->app);
        $queue->setConnectionName('deferred');
        $queue->setAfterCommitDispatcher(static fn () => throw $failure);

        if (str_starts_with($mode, 'failover')) {
            $manager = Double::for(QueueManager::class)->strict();
            $manager->allows('connection')->with('deferred')->returns($queue);
            $queue = new FailoverQueue($manager, $this->app->make(EventDispatcher::class), ['deferred'], $mode === 'failover');
            $queue->setContainer($this->app);
            $queue->setConnectionName('failover');
        }

        $factory = Double::for(QueueFactory::class)->strict();
        $factory->allows('connection')->returns($queue);
        $this->app->instance(QueueFactory::class, $factory);
        $lock = $this->app->make(Cache::class)->lock('hypervel:queue:unique:' . hash('xxh128', TestDeferredRescuedBroadcast::class) . ':');

        $transactions->begin('first', 1);
        $transactions->begin('second', 1);
        Broadcast::queue(new TestDeferredRescuedBroadcast($mode === 'event' ? true : null));
        $this->assertTrue($lock->isLocked());
        $transactions->commit('first', 1, 0);
        $this->assertTrue($lock->isLocked());

        $caught = null;
        try {
            $mode === 'rollback'
                ? $transactions->rollback('second', 0)
                : $transactions->commit('second', 1, 0);
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($mode === 'cancellation' ? $failure : null, $caught);
        $this->assertFalse($lock->isLocked());
    }

    public function testUniqueEventWithNullableCacheResolverUsesDefaultCache(): void
    {
        Queue::fake();

        $event = new TestEventUniqueWithNullableCache;
        Broadcast::queue($event);

        Queue::assertPushed(UniqueBroadcastEvent::class);

        $lockKey = 'hypervel:queue:unique:' . hash('xxh128', TestEventUniqueWithNullableCache::class) . ':';
        $this->assertFalse($this->app->get(Cache::class)->lock($lockKey, 10)->get());
    }

    public function testThrowExceptionWhenUnknownStoreIsUsed(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Broadcast connection [alien_connection] is not defined.'));

        $app = new Container;
        $app->singleton('config', fn (): Repository => new Repository([
            'broadcasting' => [
                'connections' => [
                    'my_connection' => [
                        'driver' => 'pusher',
                    ],
                ],
            ],
        ]));

        $broadcastManager = new BroadcastManager($app);

        $broadcastManager->connection('alien_connection');
    }

    public function testProviderResolvesManagerFactoryAndSelectedBroadcasterIdentities(): void
    {
        $manager = $this->app->make(BroadcastManager::class);
        $factory = $this->app->make(BroadcastingFactory::class);
        $broadcaster = $this->app->make(Broadcaster::class);

        $this->assertSame($manager, $factory);
        $this->assertSame($manager->connection(), $broadcaster);
    }

    public function testEnumIdentifiersResolveSetDefaultsAndPurge(): void
    {
        $app = new Container;
        $app->instance('config', new Repository([
            'broadcasting' => [
                'default' => 'default',
                'connections' => [
                    'default' => ['driver' => 'null'],
                    'Primary' => ['driver' => 'null'],
                    '1' => ['driver' => 'null'],
                    '0' => ['driver' => 'null'],
                ],
            ],
        ]));

        $manager = new BroadcastManager($app);

        $this->assertSame($manager->connection(BroadcastUnitIdentifier::Primary), $manager->connection('Primary'));
        $this->assertSame($manager->connection(BroadcastIntegerIdentifier::Primary), $manager->connection('1'));
        $zero = $manager->connection(BroadcastIntegerIdentifier::Zero);
        $this->assertSame($zero, $manager->connection('0'));

        $manager->setDefaultDriver(BroadcastIntegerIdentifier::Zero);
        $this->assertSame($manager->connection('0'), $manager->connection());
        $this->assertSame($manager->connection('0'), $manager->connection(''));

        $manager->purge('');
        $this->assertSame($zero, $manager->connection('0'));

        $manager->purge(BroadcastIntegerIdentifier::Zero);
        $replacement = $manager->connection('0');
        $this->assertNotSame($zero, $replacement);

        $manager->purge(null);
        $this->assertNotSame($replacement, $manager->connection('0'));
    }

    #[DataProvider('redisPrefixConfigurations')]
    public function testRedisDriverUsesCanonicalPrefixPrecedence(
        array $sharedOptions,
        array $connectionConfig,
        string $expectedPrefix,
    ): void {
        config()->set('database.redis', [
            'client' => 'phpredis',
            'options' => $sharedOptions,
            'broadcasting' => array_merge([
                'host' => '127.0.0.1',
                'port' => 6379,
                'database' => 0,
            ], $connectionConfig),
        ]);
        config()->set('broadcasting.connections.redis-test', [
            'driver' => 'redis',
            'connection' => 'broadcasting',
        ]);

        $connection = Double::for(RedisBroadcasterConnection::class)->strict();
        $connection->expects('isCluster')->returns(false);
        $connection->expects('eval')
            ->with(
                Argument::type('string'),
                0,
                Argument::type('string'),
                $expectedPrefix . 'orders',
            );

        $redis = Double::for(Redis::class)->strict();
        $redis->expects('connection')
            ->with('broadcasting')
            ->returns($connection);
        $this->app->instance('redis', $redis);

        $manager = new BroadcastManager($this->app);
        $broadcaster = $manager->connection('redis-test');

        $this->assertInstanceOf(RedisBroadcaster::class, $broadcaster);
        $broadcaster->broadcast(['orders'], 'OrderCreated');
    }

    public static function redisPrefixConfigurations(): array
    {
        return [
            'shared options' => [
                ['prefix' => 'shared.'],
                [],
                'shared.',
            ],
            'connection options override shared options' => [
                ['prefix' => 'shared.'],
                ['options' => ['prefix' => 'connection.']],
                'connection.',
            ],
            'top-level connection prefix overrides connection options' => [
                ['prefix' => 'shared.'],
                [
                    'options' => ['prefix' => 'connection.'],
                    'prefix' => 'top-level.',
                ],
                'top-level.',
            ],
            'empty top-level connection prefix overrides inherited prefix' => [
                ['prefix' => 'shared.'],
                ['prefix' => ''],
                '',
            ],
            'scalar prefix is normalized to string' => [
                [],
                ['prefix' => 123],
                '123',
            ],
        ];
    }

    public function testRoutesExcludesCsrfMiddleware(): void
    {
        $app = new Container;
        $router = new Router(new Dispatcher, $app);
        $app->instance('router', $router);

        (new BroadcastManager($app))->routes();

        $route = $router->getRoutes()->match(Request::create('/broadcasting/auth', 'POST'));

        $this->assertSame(['GET', 'POST', 'HEAD'], $route->methods());
        $this->assertSame(['web'], $route->middleware());
        $this->assertSame([PreventRequestForgery::class], $route->excludedMiddleware());
    }

    public function testUserRoutesExcludesCsrfMiddleware(): void
    {
        $app = new Container;
        $router = new Router(new Dispatcher, $app);
        $app->instance('router', $router);

        (new BroadcastManager($app))->userRoutes();

        $route = $router->getRoutes()->match(Request::create('/broadcasting/user-auth', 'POST'));

        $this->assertSame(['GET', 'POST', 'HEAD'], $route->methods());
        $this->assertSame(['web'], $route->middleware());
        $this->assertSame([PreventRequestForgery::class], $route->excludedMiddleware());
    }

    public function testRoutesAreNotRegisteredWhenCached(): void
    {
        $app = Double::for(Application::class, override: true)->strict();
        $app->expects('routesAreCached')->returns(true);
        $app->expects('make')->never()->with('router');

        $broadcastManager = new BroadcastManager($app->instance());
        $broadcastManager->routes();
    }

    public function testAuthenticatedUserResolverWorksThroughPooledManagerDriver(): void
    {
        $app = new Container;
        $app->singleton('config', fn () => new Repository([
            'broadcasting' => [
                'default' => 'test',
                'connections' => [
                    'test' => [
                        'driver' => 'custom',
                        'pool' => [
                            'min_retained_objects' => 0,
                            'max_objects' => 2,
                        ],
                    ],
                ],
            ],
        ]));
        $app->instance(ContainerContract::class, $app);
        $app->singleton(PoolFactory::class, PoolManager::class);
        Container::setInstance($app);

        $broadcastManager = new BroadcastManager($app);
        $broadcastManager->extend(
            'custom',
            fn () => new ManagerUserAuthenticationBroadcaster($app)
        );
        $broadcastManager->addPoolableDriver('custom');

        $broadcastManager->resolveAuthenticatedUserUsing(function (Request $request): array {
            return ['id' => 'user-' . $request->input('socket_id')];
        });

        $this->assertSame(
            ['id' => 'user-1.1'],
            $broadcastManager->resolveAuthenticatedUser(Request::create('/broadcasting/user-auth', 'POST', ['socket_id' => '1.1']))
        );
        $this->assertSame(
            ['id' => 'user-2.2'],
            $broadcastManager->resolveAuthenticatedUser(Request::create('/broadcasting/user-auth', 'POST', ['socket_id' => '2.2']))
        );
    }

    public function testEquivalentConnectionsConvergeAndCustomCreatorNeverReceivesPoolMetadata(): void
    {
        $connection = [
            'driver' => 'custom',
            'key' => 'shared',
            'pool' => ['max_objects' => 2],
        ];
        $app = $this->poolingApplication([
            'first' => $connection,
            'second' => $connection,
        ]);
        $received = null;
        $manager = new BroadcastManager($app);
        $manager->extend(
            'custom',
            function (ContainerContract $container, array $config) use (&$received): Broadcaster {
                $received = $config;

                return new ManagerUserAuthenticationBroadcaster($container);
            }
        );
        $manager->addPoolableDriver('custom');

        $first = $manager->connection('first');
        $second = $manager->connection('second');

        $this->assertInstanceOf(BroadcastPoolProxy::class, $first);
        $this->assertInstanceOf(BroadcastPoolProxy::class, $second);
        $this->assertSame($first->getPoolName(), $second->getPoolName());

        $first->getChannels();
        $this->assertSame([
            'driver' => 'custom',
            'key' => 'shared',
        ], $received);
    }

    public function testBuiltInSdkDriversResolveDirectlyWithoutDefaultPools(): void
    {
        $app = $this->poolingApplication([
            'reverb' => [
                'driver' => 'reverb',
                'key' => 'key',
                'secret' => 'secret',
                'app_id' => 'app',
                'options' => ['host' => '127.0.0.1'],
            ],
            'pusher' => [
                'driver' => 'pusher',
                'key' => 'key',
                'secret' => 'secret',
                'app_id' => 'app',
                'options' => ['host' => '127.0.0.1'],
            ],
            'ably' => [
                'driver' => 'ably',
                'key' => 'abcd:efg',
            ],
        ]);
        $manager = new BroadcastManager($app);

        $this->assertInstanceOf(PusherBroadcaster::class, $manager->connection('reverb'));
        $pusherBroadcaster = $manager->connection('pusher');
        $ablyBroadcaster = $manager->connection('ably');

        $this->assertInstanceOf(PusherBroadcaster::class, $pusherBroadcaster);
        $this->assertInstanceOf(Ably2Broadcaster::class, $ablyBroadcaster);
        $this->assertSame([], $app->make(PoolFactory::class)->getPools());
        $this->assertSame([], $manager->getPoolableDrivers());

        $replacementPusher = Double::for(Pusher::class)->strict();
        $manager->setDefaultDriver('pusher');
        $manager->setPusher($replacementPusher);
        $this->assertSame($replacementPusher, $manager->getPusher());

        $replacementAbly = AblyServer::createHttpClient('replacement:key');
        $manager->setDefaultDriver('ably');
        $manager->setAbly($replacementAbly);
        $this->assertSame($replacementAbly, $manager->getAbly());
    }

    public function testAblyDriverAcceptsAnSdkOneClientFromAnOverriddenFactory(): void
    {
        $config = ['driver' => 'ably', 'key' => 'abcd:efg'];
        $app = $this->poolingApplication(['ably' => $config]);
        $ably = new AblyRest($config);
        $manager = Double::for(new BroadcastManager($app))->passthru();
        $manager->expects('ably')->with($config)->returns($ably);

        $broadcaster = $manager->connection('ably');

        $this->assertSame(AblyBroadcaster::class, $broadcaster::class);
        $this->assertSame($ably, $broadcaster->getAbly());
    }

    public function testPublicPusherFactoryAcceptsAPartialRecord(): void
    {
        $manager = new BroadcastManager(new Container);

        $this->assertInstanceOf(Pusher::class, $manager->pusher([
            'key' => 'key',
            'secret' => 'secret',
            'app_id' => 'app',
        ]));
    }

    public function testPurgeInvalidatesCachedAndUncachedBroadcasterPoolsWhileForgetIsCacheOnly(): void
    {
        $app = $this->poolingApplication([
            'custom' => ['driver' => 'custom'],
        ]);
        $manager = new BroadcastManager($app);
        $manager->extend(
            'custom',
            fn (ContainerContract $container) => new ManagerUserAuthenticationBroadcaster($container)
        );
        $manager->addPoolableDriver('custom');

        $driver = $manager->connection('custom');
        $this->assertInstanceOf(BroadcastPoolProxy::class, $driver);
        $identity = $driver->getPoolName();
        $pools = $app->make(PoolFactory::class);
        $driver->getChannels();
        $this->assertTrue($pools->has($identity));

        $manager->forgetDrivers();
        $this->assertTrue($pools->has($identity));

        $cachedAgain = $manager->connection('custom');
        $this->assertInstanceOf(BroadcastPoolProxy::class, $cachedAgain);

        $manager->purge('custom');
        $this->assertFalse($pools->has($identity));

        $driver->getChannels();
        $this->assertTrue($pools->has($identity));

        $manager->purge('custom');
        $this->assertFalse($pools->has($identity));
    }

    public function testMercureDriverNameMustMatchTheNameUsedForDispatchAndPurge(): void
    {
        $app = $this->getApp(['broadcasting' => ['connections' => ['hub' => $this->mercureConfig(['driver' => 'Mercure'])]]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Driver [Mercure] is not supported.');

        (new BroadcastManager($app))->connection('hub');
    }

    public function testPurgeAllowsMercurePoolReconfigurationAndClosesAnUncachedPool(): void
    {
        $app = $this->getApp(['broadcasting' => ['connections' => ['mercure' => $this->mercureConfig([
            'driver' => 'mercure',
            'pool' => ['max_objects' => 2],
        ])]]]);
        $manager = new BroadcastManager($app);
        $hub = $manager->connection('mercure')->getHub();
        $pools = $app->make(PoolFactory::class);
        $pools->getOrCreate($hub->getDefinition(), static fn (): stdClass => new stdClass);

        $app->make('config')->set('broadcasting.connections.mercure.pool.max_objects', 3);
        $manager->purge('mercure');
        $hub = $manager->connection('mercure')->getHub();
        $pool = $pools->getOrCreate($hub->getDefinition(), static fn (): stdClass => new stdClass);
        $this->assertSame(3, $pool->getOptions()->maxObjects);

        $manager->forgetDrivers();
        $this->assertTrue($pools->has($hub->getPoolName()));
        $manager->purge('mercure');
        $this->assertFalse($pools->has($hub->getPoolName()));
    }

    public function testPooledConstructionFailureNamesTheDriverNotAConvergedConnection(): void
    {
        $connection = ['driver' => 'redis', 'connection' => 'default'];
        $app = $this->poolingApplication([
            'first' => $connection,
            'second' => $connection,
        ]);
        $app->singleton('redis', fn () => throw new Exception('Redis unavailable.'));
        $manager = new BroadcastManager($app);
        $manager->addPoolableDriver('redis');

        $first = $manager->connection('first');
        $second = $manager->connection('second');
        $this->assertInstanceOf(BroadcastPoolProxy::class, $first);
        $this->assertInstanceOf(BroadcastPoolProxy::class, $second);
        $this->assertSame($first->getPoolName(), $second->getPoolName());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Failed to create broadcaster for driver "redis" with error: Redis unavailable.');

        $second->auth(Request::create('/broadcasting/auth', 'POST'));
    }

    public function testCustomDriverClosureBoundObjectIsBroadcastManager(): void
    {
        $app = new Container;
        $app->singleton('config', fn () => new Repository([
            'broadcasting' => [
                'connections' => [
                    'test' => [
                        'driver' => 'custom',
                    ],
                ],
            ],
        ]));

        $broadcastManager = new BroadcastManager($app);

        $boundInstance = null;
        $broadcastManager->extend('custom', function () use (&$boundInstance) {
            $boundInstance = $this;

            return Double::for(Broadcaster::class)->strict();
        });

        $broadcastManager->connection('test');
        $this->assertSame($broadcastManager, $boundInstance);
    }

    public function testCustomDriverStaticClosure(): void
    {
        $app = new Container;
        $app->singleton('config', fn () => new Repository([
            'broadcasting' => [
                'connections' => [
                    'test' => ['driver' => 'custom'],
                ],
            ],
        ]));
        $driver = Double::for(Broadcaster::class)->strict();
        $manager = new BroadcastManager($app);

        $manager->extend('custom', static fn () => $driver);

        $this->assertSame($driver, $manager->connection('test'));
    }

    public function testInvokableObjectDriverClosure(): void
    {
        $app = new Container;
        $app->singleton('config', fn () => new Repository([
            'broadcasting' => [
                'connections' => [
                    'test' => ['driver' => 'custom'],
                ],
            ],
        ]));
        $driver = Double::for(Broadcaster::class)->strict();
        $manager = new BroadcastManager($app);
        $creator = new ManagerCustomBroadcastCreator($driver);

        $manager->extend('custom', $creator(...));

        $this->assertSame($driver, $manager->connection('test'));
    }

    public function testThrowExceptionWhenDriverCreationFails(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Failed to create broadcaster for connection "failing" with error: Redis unavailable.');

        $app = new Container;
        $app->singleton('config', fn () => new Repository([
            'broadcasting' => [
                'connections' => [
                    'failing' => [
                        'driver' => 'redis',
                    ],
                ],
            ],
        ]));
        $app->singleton('redis', fn () => throw new Exception('Redis unavailable.'));

        $broadcastManager = new BroadcastManager($app);
        $broadcastManager->connection('failing');
    }

    public function testBroadcastManagerCanResolveBackedEnumConnection(): void
    {
        $app = new Container;
        $app->singleton('config', fn () => new Repository([
            'broadcasting' => [
                'connections' => [
                    'log' => ['driver' => 'log'],
                ],
            ],
        ]));

        $driver = Double::for(Broadcaster::class)->strict();
        $manager = new BroadcastManager($app);
        $manager->extend('log', static fn () => $driver);

        $this->assertSame($driver, $manager->connection(BroadcastConnectionName::Log));
        $this->assertSame($manager->connection('log'), $manager->connection(BroadcastConnectionName::Log));
    }

    public function testBroadcastManagerCanResolveBackedEnumDriver(): void
    {
        $app = new Container;
        $app->singleton('config', fn () => new Repository([
            'broadcasting' => [
                'connections' => [
                    'log' => ['driver' => 'log'],
                ],
            ],
        ]));

        $driver = Double::for(Broadcaster::class)->strict();
        $manager = new BroadcastManager($app);
        $manager->extend('log', static fn () => $driver);

        $this->assertSame($driver, $manager->driver(BroadcastConnectionName::Log));
        $this->assertSame($manager->driver('log'), $manager->driver(BroadcastConnectionName::Log));
    }

    public function testSetDefaultDriverAcceptsBackedEnum(): void
    {
        $app = new Container;
        $app->singleton('config', fn () => new Repository([
            'broadcasting' => [
                'default' => 'null',
                'connections' => [],
            ],
        ]));

        $manager = new BroadcastManager($app);
        $manager->setDefaultDriver(BroadcastConnectionName::Log);

        $this->assertSame('log', $app->make('config')->get('broadcasting.default'));
    }

    public function testPurgeAcceptsBackedEnum(): void
    {
        $app = new Container;
        $app->singleton('config', fn () => new Repository([
            'broadcasting' => [
                'connections' => [
                    'log' => ['driver' => 'log'],
                ],
            ],
        ]));

        $manager = new BroadcastManager($app);
        $manager->extend('log', static fn () => Double::for(Broadcaster::class)->strict());

        $instance1 = $manager->connection(BroadcastConnectionName::Log);
        $manager->purge(BroadcastConnectionName::Log);
        $instance2 = $manager->connection(BroadcastConnectionName::Log);

        $this->assertNotSame($instance1, $instance2);
    }

    public function testMercureRequiresAUrl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('"url"');

        (new BroadcastManager($this->getApp([])))->mercure(['secret' => str_repeat('s', 32)]);
    }

    public function testAsyncMercureRequiresAUrl(): void
    {
        $manager = new BroadcastManager($this->getApp([
            'broadcasting' => ['connections' => ['mercure' => ['driver' => 'mercure', 'secret' => str_repeat('s', 32), 'async' => true]]],
        ]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('"url"');

        $manager->connection('mercure');
    }

    public function testMercureEventsAreBroadcastNow(): void
    {
        Bus::fake();
        Queue::fake();

        config([
            'broadcasting.default' => 'mercure',
            'broadcasting.connections.mercure' => $this->mercureConfig(['driver' => 'mercure']),
        ]);

        Broadcast::queue(new TestEvent);

        Bus::assertDispatched(BroadcastEvent::class);
        Queue::assertNotPushed(BroadcastEvent::class);
    }

    #[DataProvider('mercureQueueSemantics')]
    public function testMercurePreservesExplicitQueueSemantics(ShouldBroadcast $event, bool $queued): void
    {
        Bus::fake();
        Queue::fake();

        config([
            'broadcasting.default' => 'mercure',
            'broadcasting.connections.mercure' => $this->mercureConfig(['driver' => 'mercure']),
        ]);

        Broadcast::queue($event);

        if ($queued) {
            Bus::assertNotDispatched(BroadcastEvent::class);
            Queue::assertPushed($event instanceof ShouldBeUnique ? UniqueBroadcastEvent::class : BroadcastEvent::class);
        } else {
            Bus::assertDispatched(BroadcastEvent::class);
            Queue::assertNothingPushed();
        }
    }

    /**
     * Provide Mercure events with their expected queue routing.
     */
    public static function mercureQueueSemantics(): array
    {
        return [
            'outbox contract' => [new class extends TestEvent implements ShouldQueueViaOutbox {}, true],
            'outbox property' => [new class extends TestEvent {
                public bool $viaOutbox = true;
            }, true],
            'before commit' => [new class extends TestEvent {
                public bool $afterCommit = false;
            }, false],
            'outbox explicitly disabled' => [new class extends TestEvent implements ShouldQueueViaOutbox {
                public bool $viaOutbox = false;
            }, false],
            'explicit immediate unique event' => [new class extends TestEventUnique implements ShouldBroadcastNow {}, false],
        ];
    }

    public function testUniqueMercurePublishesWithoutAWorkerAndReleasesTheLock(): void
    {
        $published = 0;
        $manager = $this->synchronousMercureManager(function () use (&$published, &$manager): void {
            ++$published;
            if ($published === 1) {
                $manager->queue(new TestSynchronousMercureUniqueEvent);
            }
        });

        $manager->queue(new TestSynchronousMercureUniqueEvent);
        $this->assertSame(1, $published);
        $manager->queue(new TestSynchronousMercureUniqueEvent);
        $this->assertSame(2, $published);
    }

    public function testMercureDefersDeduplicatesAndRollsBackWithoutAWorker(): void
    {
        $published = 0;
        $manager = $this->synchronousMercureManager(function () use (&$published): void {
            ++$published;
        });

        DB::beginTransaction();
        $manager->queue(new TestSynchronousMercureUniqueEvent(true));
        $manager->queue(new TestSynchronousMercureUniqueEvent(true));
        $this->assertSame(0, $published);
        DB::rollBack();
        $this->assertSame(0, $published);
        DB::beginTransaction();
        $manager->queue(new TestSynchronousMercureUniqueEvent(true));
        $manager->queue(new TestSynchronousMercureUniqueEvent(true));
        $this->assertSame(0, $published);
        DB::commit();
        $this->assertSame(1, $published);
        $manager->queue(new TestSynchronousMercureUniqueEvent(true));
        $this->assertSame(2, $published);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSynchronousMercurePreservesNonSerializableEvents(bool $afterCommit): void
    {
        $published = 0;
        $manager = $this->synchronousMercureManager(function () use (&$published): void {
            ++$published;
        });

        DB::beginTransaction();
        $manager->queue(new TestNonSerializableMercureEvent($afterCommit));
        $this->assertSame($afterCommit ? 0 : 1, $published);
        DB::commit();
        $this->assertSame(1, $published);
    }

    #[TestWith(['publish'])]
    #[TestWith(['commit cleanup'])]
    #[TestWith(['rollback cleanup'])]
    public function testDeferredMercureRescuesPublicationAndLockCleanupFailures(string $phase): void
    {
        $failure = new RuntimeException('Broadcast operation failed.');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($failure), []);
        $this->app->instance(ExceptionHandler::class, $handler);
        $published = 0;
        $manager = $this->synchronousMercureManager(function () use (&$published, $phase, $failure): void {
            ++$published;
            if ($phase === 'publish') {
                throw $failure;
            }
        });
        if ($phase !== 'publish') {
            DispatchLockContext::captureReleaseContextUsing(static fn () => static function (Closure $release) use ($failure): void {
                $release();
                throw $failure;
            });
        }

        DB::beginTransaction();
        $manager->queue(new TestRescuedMercureEvent(true));
        $lock = $this->app->make(Cache::class)->lock('hypervel:queue:unique:' . hash('xxh128', TestRescuedMercureEvent::class) . ':');
        $this->assertTrue($lock->isLocked());
        $phase === 'rollback cleanup' ? DB::rollBack() : DB::commit();
        $this->assertSame($phase === 'rollback cleanup' ? 0 : 1, $published);
        $this->assertFalse($lock->isLocked());
    }

    public function testMercureConnectionSelectionPreservesZeroValuedEnums(): void
    {
        Bus::fake();
        Queue::fake();

        config([
            'broadcasting.default' => 'log',
            'broadcasting.connections.0' => $this->mercureConfig(['driver' => 'mercure']),
        ]);

        Broadcast::queue(new class extends TestEvent {
            /**
             * Get the connections used to broadcast the event.
             */
            public function broadcastConnections(): array
            {
                return [BroadcastIntegerIdentifier::Zero];
            }
        });

        Bus::assertDispatched(BroadcastEvent::class);
        Queue::assertNotPushed(BroadcastEvent::class);
    }

    public function testAsyncMercureEventsAreQueued(): void
    {
        Bus::fake();
        Queue::fake();

        config([
            'broadcasting.default' => 'mercure',
            'broadcasting.connections.mercure' => $this->mercureConfig(['driver' => 'mercure', 'async' => true]),
        ]);

        Broadcast::queue(new TestEvent);

        Bus::assertNotDispatched(BroadcastEvent::class);
        Queue::assertPushed(BroadcastEvent::class);
    }

    public function testEventsBroadcastToMercureAndOtherConnectionsAreQueued(): void
    {
        Bus::fake();
        Queue::fake();

        config([
            'broadcasting.default' => 'mercure',
            'broadcasting.connections.mercure' => $this->mercureConfig(['driver' => 'mercure']),
            'broadcasting.connections.log' => ['driver' => 'log'],
        ]);

        Broadcast::queue(new TestEventOnMercureAndLog);

        Bus::assertNotDispatched(BroadcastEvent::class);
        Queue::assertPushed(BroadcastEvent::class);
    }

    public function testMercureRequiresASecret(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('"secret"');

        (new BroadcastManager($this->getApp([])))->mercure(['url' => 'https://hub.test/.well-known/mercure']);
    }

    public function testMercureRejectsAShortHmacSecret(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('at least 32 bytes');

        (new BroadcastManager($this->getApp([])))->mercure($this->mercureConfig(['secret' => 'too-short']));
    }

    public function testConnectionConfigIsHiddenFromExceptionTraces(): void
    {
        $manager = new BroadcastManager($this->getApp([]));

        $this->assertTraceArgumentsHide(
            'short-secret',
            fn () => $manager->mercure($this->mercureConfig(['secret' => 'short-secret'])),
        );
    }

    public function testMercureRejectsANegativePublishExpiration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('publish_expiration');

        (new BroadcastManager($this->getApp([])))->mercure($this->mercureConfig(['publish_expiration' => -1]));
    }

    public function testMercureRejectsAPublishExpirationTruncatingToZeroSeconds(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('publish_expiration');

        (new BroadcastManager($this->getApp([])))->mercure($this->mercureConfig(['publish_expiration' => 0.01]));
    }

    public function testMercureAcceptsASubMinutePublishExpiration(): void
    {
        $hub = (new BroadcastManager($this->getApp([])))->mercure($this->mercureConfig(['publish_expiration' => 0.5]));

        $claims = $this->decodeJwtClaims($hub->getProvider()->getJwt());

        $this->assertEqualsWithDelta(30, $claims['exp'] - $claims['iat'], 1);
    }

    public function testMercureRejectsANonPositiveSubscribeExpiration(): void
    {
        $manager = new BroadcastManager($this->getApp([
            'broadcasting' => ['connections' => ['mercure' => $this->mercureConfig(['driver' => 'mercure', 'subscribe_expiration' => 0])]],
        ]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('subscribe_expiration');

        $manager->connection('mercure');
    }

    public function testMercureRejectsASubscribeExpirationTruncatingToZeroSeconds(): void
    {
        $manager = new BroadcastManager($this->getApp([
            'broadcasting' => ['connections' => ['mercure' => $this->mercureConfig(['driver' => 'mercure', 'subscribe_expiration' => 0.01])]],
        ]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('subscribe_expiration');

        $manager->connection('mercure');
    }

    public function testMercureAcceptsASubMinuteSubscribeExpiration(): void
    {
        $manager = new BroadcastManager($this->getApp([
            'broadcasting' => ['connections' => ['mercure' => $this->mercureConfig(['driver' => 'mercure', 'subscribe_expiration' => 0.5])]],
        ]));

        $this->assertInstanceOf(MercureBroadcaster::class, $manager->connection('mercure'));
    }

    public function testMercureRejectsAMalformedEncryptionKey(): void
    {
        $manager = new BroadcastManager($this->getApp([
            'broadcasting' => ['connections' => ['mercure' => $this->mercureConfig(['driver' => 'mercure', 'encryption_key' => 'not-a-valid-key'])]],
        ]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('encryption_key');

        $manager->connection('mercure');
    }

    #[TestWith([null, 'http://localhost/.well-known/mercure'])]
    #[TestWith(['__host-mercure', 'http://localhost/.well-known/mercure'])]
    #[TestWith([null, 'HTTP://localhost/.well-known/mercure'])]
    public function testMercureRejectsASecurePrefixedCookieOverAPlainHttpPublicUrl(?string $cookieName, string $publicUrl): void
    {
        $manager = new BroadcastManager($this->getApp([
            'broadcasting' => ['connections' => ['mercure' => $this->mercureConfig([
                'driver' => 'mercure',
                'public_url' => $publicUrl,
                'cookie_name' => $cookieName,
            ])]],
        ]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('cookie_name');

        $manager->connection('mercure');
    }

    #[TestWith(['mercureAuthorization'])]
    #[TestWith(['__mercure'])]
    public function testMercureAcceptsAPlainHttpPublicUrlWithAnUnprefixedCookieName(string $cookieName): void
    {
        $manager = new BroadcastManager($this->getApp([
            'broadcasting' => ['connections' => ['mercure' => $this->mercureConfig([
                'driver' => 'mercure',
                'public_url' => 'http://localhost/.well-known/mercure',
                'cookie_name' => $cookieName,
            ])]],
        ]));

        $this->assertInstanceOf(MercureBroadcaster::class, $manager->connection('mercure'));
    }

    public function testMercureAcceptsABase64PrefixedEncryptionKey(): void
    {
        $manager = new BroadcastManager($this->getApp([
            'broadcasting' => ['connections' => ['mercure' => $this->mercureConfig([
                'driver' => 'mercure',
                'encryption_key' => 'base64:' . base64_encode(random_bytes(32)),
            ])]],
        ]));

        $this->assertInstanceOf(MercureBroadcaster::class, $manager->connection('mercure'));
    }

    public function testMercureDefaultsTheRfc9068Claims(): void
    {
        $manager = new BroadcastManager($this->getApp(['app' => ['url' => 'https://app.test']]));

        $hub = $manager->mercure($this->mercureConfig());

        $claims = $this->decodeJwtClaims($hub->getFactory()->create());

        $this->assertSame('https://app.test', $claims['iss']);
        $this->assertSame('https://app.test', $claims['client_id']);
        $this->assertSame('https://hub.test/.well-known/mercure', $claims['aud']);
        $this->assertSame('anonymous', $claims['sub']);

        $publishClaims = $this->decodeJwtClaims($hub->getProvider()->getJwt());

        $this->assertSame('https://app.test', $publishClaims['iss']);
        $this->assertSame('https://app.test', $publishClaims['client_id']);
        $this->assertSame('https://hub.test/.well-known/mercure', $publishClaims['aud']);
    }

    public function testMercureTokensTargetTheUrlTheyAreSentTo(): void
    {
        $manager = new BroadcastManager($this->getApp(['app' => ['url' => 'https://app.test']]));

        $hub = $manager->mercure($this->mercureConfig([
            'url' => 'http://mercure:3000/.well-known/mercure',
            'public_url' => 'https://hub.test/.well-known/mercure',
        ]));

        $this->assertSame('https://hub.test/.well-known/mercure', $this->decodeJwtClaims($hub->getFactory()->create())['aud']);
        $this->assertSame('http://mercure:3000/.well-known/mercure', $this->decodeJwtClaims($hub->getProvider()->getJwt())['aud']);
    }

    public function testMercureTreatsABlankPublicUrlAsUnset(): void
    {
        $manager = new BroadcastManager($this->getApp(['app' => ['url' => 'https://app.test']]));

        $hub = $manager->mercure($this->mercureConfig(['public_url' => '']));

        $this->assertSame('https://hub.test/.well-known/mercure', $hub->getPublicUrl());
        $this->assertSame($hub->getPublicUrl(), $this->decodeJwtClaims($hub->getFactory()->create())['aud']);
    }

    public function testMercurePublishTokenTargetsTheResolvedRelativeHubUrl(): void
    {
        $manager = new BroadcastManager($this->getApp(['app' => ['url' => 'https://app.test']]));

        $hub = $manager->mercure($this->mercureConfig(['url' => '/.well-known/mercure']));

        $this->assertStringStartsWith('http', $hub->getUrl());
        $this->assertSame($hub->getUrl(), $this->decodeJwtClaims($hub->getProvider()->getJwt())['aud']);
        $this->assertSame($hub->getPublicUrl(), $this->decodeJwtClaims($hub->getFactory()->create())['aud']);
    }

    public function testMercureSubscriberTokenTargetsTheResolvedRelativePublicUrl(): void
    {
        $manager = new BroadcastManager($this->getApp(['app' => ['url' => 'https://app.test']]));

        $hub = $manager->mercure($this->mercureConfig(['public_url' => '/.well-known/mercure']));

        $this->assertStringStartsWith('http', $hub->getPublicUrl());
        $this->assertSame($hub->getPublicUrl(), $this->decodeJwtClaims($hub->getFactory()->create())['aud']);
        $this->assertSame('https://hub.test/.well-known/mercure', $this->decodeJwtClaims($hub->getProvider()->getJwt())['aud']);
    }

    public function testMercureExplicitClaimsWinOverTheDefaults(): void
    {
        $manager = new BroadcastManager($this->getApp(['app' => ['url' => 'https://app.test']]));

        $hub = $manager->mercure($this->mercureConfig([
            'claims' => ['iss' => 'https://issuer.test', 'aud' => 'https://audience.test', 'client_id' => 'my-app'],
        ]));

        $claims = $this->decodeJwtClaims($hub->getFactory()->create());

        $this->assertSame('https://issuer.test', $claims['iss']);
        $this->assertSame('https://audience.test', $claims['aud']);
        $this->assertSame('my-app', $claims['client_id']);
        $this->assertSame('https://audience.test', $this->decodeJwtClaims($hub->getProvider()->getJwt())['aud']);
    }

    public function testMercureSideSpecificSecretsTakePrecedence(): void
    {
        $manager = new BroadcastManager($this->getApp([]));

        $hub = $manager->mercure($this->mercureConfig([
            'subscribe_secret' => str_repeat('a', 32),
            'publish_secret' => str_repeat('b', 32),
        ]));

        $this->assertJwtSignedWith($hub->getFactory()->create(), str_repeat('a', 32));
        $this->assertJwtSignedWith($hub->getProvider()->getJwt(), str_repeat('b', 32));
    }

    #[DataProvider('mercureAudienceProvider')]
    public function testMercureAudience(string $appUrl, array $config, string|array $audience, ?string $publishAudience = null): void
    {
        $manager = new BroadcastManager($this->getApp(['app' => ['url' => $appUrl]]));
        $hub = $manager->mercure($config + ['url' => '/.well-known/mercure', 'secret' => str_repeat('s', 32)]);

        $claims = $this->decodeJwtClaims($hub->getFactory()->create());
        $publishClaims = $this->decodeJwtClaims($hub->getProvider()->getJwt());

        $this->assertSame($audience, $claims['aud']);
        $this->assertSame($publishAudience ?? $audience, $publishClaims['aud']);
    }

    public static function mercureAudienceProvider(): array
    {
        return [
            'trailing slash' => [
                'https://app.test/', [], 'https://app.test/.well-known/mercure',
            ],
            'application path' => [
                'https://app.test/app/', [], 'https://app.test/.well-known/mercure',
            ],
            'application query and fragment' => [
                'https://app.test/app/?source=test#section', [], 'https://app.test/.well-known/mercure',
            ],
            'non-default port' => [
                'https://app.test:8443/app', [], 'https://app.test:8443/.well-known/mercure',
            ],
            'IPv6 host' => [
                'https://[::1]:8443/app', [], 'https://[::1]:8443/.well-known/mercure',
            ],
            'plain HTTP' => [
                'http://localhost:8080', [], 'http://localhost:8080/.well-known/mercure',
            ],
            'empty public URL' => [
                'https://app.test', ['public_url' => ''], 'https://app.test/.well-known/mercure',
            ],
            'explicit public URL' => [
                'https://app.test', ['public_url' => 'https://hub.test/events'], 'https://hub.test/events', 'https://app.test/.well-known/mercure',
            ],
            'explicit audience' => [
                'https://app.test', ['claims' => ['aud' => 'urn:mercure:hub']], 'urn:mercure:hub',
            ],
            'multiple explicit audiences' => [
                'https://app.test',
                ['claims' => ['aud' => ['https://hub.test/.well-known/mercure', 'urn:mercure:hub']]],
                ['https://hub.test/.well-known/mercure', 'urn:mercure:hub'],
            ],
            'different issuer' => [
                'https://app.test', ['claims' => ['iss' => 'https://issuer.test']], 'https://app.test/.well-known/mercure',
            ],
        ];
    }

    #[TestWith(['urn:mercure:one'])]
    #[TestWith([['urn:mercure:one', 'urn:mercure:two']])]
    public function testMercureClaimsOverrideSetsTheSubscriberAudience(string|array $audience): void
    {
        $manager = new class($this->getApp(['app' => ['url' => 'https://app.test']]), $audience) extends BroadcastManager {
            /**
             * Create a manager with application-specific audience claims.
             */
            public function __construct(ContainerContract $app, protected string|array $audience)
            {
                parent::__construct($app);
            }

            /**
             * Supply the application's audience.
             */
            protected function mercureClaims(array $config): array
            {
                return ['aud' => $this->audience] + parent::mercureClaims($config);
            }
        };
        $hub = $manager->mercure($this->mercureConfig(['url' => '/.well-known/mercure']));

        $this->assertSame($audience, $this->decodeJwtClaims($hub->getFactory()->create())['aud']);
        $this->assertSame($hub->getUrl(), $this->decodeJwtClaims($hub->getProvider()->getJwt())['aud']);
    }

    public function testMercureAcceptsAUrlGeneratorContractImplementation(): void
    {
        $application = $this->getApp([]);
        $urls = Double::for(UrlGeneratorContract::class)->strict();
        $urls->allows('to')->with('/.well-known/mercure')->returns('https://hub.test/events');
        $application->instance('url', $urls);
        $hub = (new BroadcastManager($application))->mercure($this->mercureConfig(['url' => '/.well-known/mercure']));

        $this->assertSame('https://hub.test/events', $hub->getUrl());
        $this->assertSame('https://hub.test/events', $hub->getPublicUrl());
        $this->assertSame('https://hub.test/events', $this->decodeJwtClaims($hub->getFactory()->create())['aud']);
        $this->assertSame('https://hub.test/events', $this->decodeJwtClaims($hub->getProvider()->getJwt())['aud']);
    }

    public function testExplicitMercureTokenAudienceDoesNotResolveTheDefaultUrl(): void
    {
        $application = $this->getApp([]);
        $urls = Double::for(UrlGeneratorContract::class)->strict();
        $urls->expects('to')->never();
        $application->instance('url', $urls);
        $hub = (new BroadcastManager($application))->mercure($this->mercureConfig(['url' => '/.well-known/mercure']));

        $claims = $this->decodeJwtClaims($hub->getFactory()->create([], ['aud' => 'urn:mercure:custom']));

        $this->assertSame('urn:mercure:custom', $claims['aud']);
    }

    public function testRelativeMercureUrlsAndAudienceFollowTheCurrentOrigin(): void
    {
        $application = $this->getApp(['app' => ['url' => 'https://app.test']]);
        $manager = new BroadcastManager($application);
        $hub = $manager->mercure($this->mercureConfig(['url' => '/.well-known/mercure']));
        $urls = $application->make('url');

        foreach (['https://first.test', 'https://second.test'] as $origin) {
            $urls->useOrigin($origin);
            $this->assertSame($origin . '/.well-known/mercure', $hub->getUrl());
            $this->assertSame($origin . '/.well-known/mercure', $hub->getPublicUrl());
            $this->assertSame($origin . '/.well-known/mercure', $this->decodeJwtClaims($hub->getFactory()->create())['aud']);
            $this->assertSame($origin . '/.well-known/mercure', $this->decodeJwtClaims($hub->getProvider()->getJwt())['aud']);
        }
    }

    public function testRelativeMercureCookieSchemeIsValidatedDuringAuthorization(): void
    {
        $manager = new BroadcastManager($this->getApp([
            'app' => ['url' => 'http://app.test'],
            'broadcasting' => ['connections' => ['mercure' => $this->mercureConfig([
                'driver' => 'mercure', 'url' => '/.well-known/mercure',
            ])]],
        ]));
        $broadcaster = $manager->connection('mercure');
        $request = Request::create('https://app.test/broadcasting/auth', 'POST', ['channel_names' => ['news']]);
        $request->setUserResolver(static fn (): null => null);
        RequestContext::set($request);

        $response = $broadcaster->auth($request);
        $this->assertTrue($response->headers->getCookies()[0]->isSecure());

        $request = Request::create('http://app.test/broadcasting/auth', 'POST', ['channel_names' => ['news']]);
        $request->setUserResolver(static fn (): null => null);
        RequestContext::set($request);
        $manager->getApplication()->make('url')->setRequest($request);
        $this->expectException(MercureInvalidArgumentException::class);
        $broadcaster->auth($request);
    }

    public function testMercureKeepsPoolControlsAndCustomCreatorsDoNotReceiveThem(): void
    {
        $config = $this->mercureConfig([
            'driver' => 'mercure',
            'pool' => ['max_objects' => 2],
        ]);
        $manager = new BroadcastManager($this->getApp(['broadcasting' => ['connections' => ['mercure' => $config]]]));
        $hub = $manager->connection('mercure')->getHub();

        $this->assertInstanceOf(MercureHub::class, $hub);
        $this->assertSame(2, $hub->getDefinition()->options->maxObjects);

        $manager->forgetDrivers();
        $driver = Double::for(Broadcaster::class)->strict();
        $received = null;
        $manager->extend('mercure', static function (ContainerContract $app, array $config) use (&$received, $driver): Broadcaster {
            $received = $config;
            return $driver;
        });

        $this->assertSame($driver, $manager->connection('mercure'));
        $this->assertArrayNotHasKey('pool', $received);
    }

    public function testFlushStateClearsDefaultRouteMiddlewareAndBroadcasterState(): void
    {
        Broadcast::appendDefaultRouteMiddleware('tenancy.example');
        Broadcast::channel('orders.{order}', static fn (): bool => true);
        Broadcast::channel('status', static fn (): bool => true, ['global' => true]);
        BaseBroadcaster::formatChannelsUsing(static fn (array $channels): array => $channels);
        BaseBroadcaster::authorizeChannelsUsing(static fn (Request $request, string $channel): string => $channel);

        Broadcast::flushState();

        $this->assertSame([], Broadcast::getChannels()->all());
        $this->assertSame([], BaseBroadcaster::scopedChannels());
        $this->assertSame([], BaseBroadcaster::globalChannels());
        $this->assertNull(BaseBroadcaster::channelFormatter());

        Broadcast::routes();
        $route = $this->app->make(Router::class)->getRoutes()->match(Request::create('/broadcasting/auth', 'POST'));
        $this->assertSame(['web'], $route->middleware());
    }

    /**
     * Create a Mercure manager that uses the real dispatch path without a queue worker.
     */
    protected function synchronousMercureManager(Closure $publish): BroadcastManager
    {
        config([
            'queue.default' => 'null',
            'cache.default' => 'array',
            'broadcasting.default' => 'mercure',
            'broadcasting.connections.mercure' => ['driver' => 'mercure', 'async' => false],
        ]);
        $broadcaster = Double::for(Broadcaster::class)->strict();
        $broadcaster->allows('broadcast')->resolves($publish);
        $manager = $this->app->make(BroadcastManager::class);
        $manager->extend('mercure', static fn () => $broadcaster);

        return $manager;
    }

    /**
     * Build a remote Mercure connection configuration.
     */
    protected function mercureConfig(array $overrides = []): array
    {
        return $overrides + [
            'url' => 'https://hub.test/.well-known/mercure',
            'secret' => str_repeat('s', 32),
        ];
    }

    /**
     * Decode generated token claims for assertions.
     */
    protected function decodeJwtClaims(string $jwt): array
    {
        $payload = explode('.', $jwt)[1];

        return json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
    }

    /**
     * Check that a token uses the configured signing secret.
     */
    protected function assertJwtSignedWith(string $jwt, string $secret): void
    {
        [$header, $payload, $signature] = explode('.', $jwt);

        $this->assertSame(
            rtrim(strtr(base64_encode(hash_hmac('sha256', $header . '.' . $payload, $secret, true)), '+/', '-_'), '='),
            $signature
        );
    }

    /**
     * Create an isolated application with URL generation and client pooling.
     */
    protected function getApp(array $userConfig): Container
    {
        $app = new Container;
        $app->instance('config', new Repository($userConfig));
        $app->instance('url', new UrlGenerator(new RouteCollection, Request::create($userConfig['app']['url'] ?? 'http://localhost')));
        $app->singleton(PoolFactory::class, PoolManager::class);

        return $app;
    }

    /**
     * Create an application with object pooling and broadcast connections.
     */
    protected function poolingApplication(array $connections): Container
    {
        $app = new Container;
        $app->instance(ContainerContract::class, $app);
        $app->instance('config', new Repository([
            'broadcasting' => [
                'default' => array_key_first($connections),
                'connections' => $connections,
            ],
        ]));
        $app->singleton(PoolFactory::class, PoolManager::class);
        Container::setInstance($app);

        return $app;
    }
}

enum BroadcastConnectionName: string
{
    case Log = 'log';
}

class TestEvent implements ShouldBroadcast
{
    /**
     * Get the channels the event should broadcast on.
     *
     * @return Channel[]|string[]
     */
    public function broadcastOn(): array
    {
        return [];
    }
}

class TestDeferredRescuedBroadcast extends TestEvent implements ShouldBeUnique, ShouldRescue
{
    /**
     * Create an event with an optional commit preference.
     */
    public function __construct(public ?bool $afterCommit = null)
    {
    }
}

class TestFailingDeferredBroadcastQueue extends SyncQueue
{
    /**
     * Create a queue that fails when it executes a payload.
     */
    public function __construct(private Throwable $failure, bool $afterCommit)
    {
        parent::__construct($afterCommit);
    }

    /**
     * Fail before the queued broadcast can run.
     */
    protected function executePayload(string $payload, ?string $queue = null): int
    {
        throw $this->failure;
    }
}

class TestSynchronousMercureUniqueEvent extends TestEvent implements ShouldBeUnique
{
    /**
     * Create a unique event with the given commit preference.
     */
    public function __construct(public bool $afterCommit = false)
    {
    }

    /**
     * Get the channels the event should broadcast on.
     */
    public function broadcastOn(): array
    {
        return ['test'];
    }
}

class TestNonSerializableMercureEvent extends TestSynchronousMercureUniqueEvent
{
    private Closure $callback;

    /**
     * Create an event containing a nonserializable callback.
     */
    public function __construct(bool $afterCommit)
    {
        parent::__construct($afterCommit);
        $this->callback = static fn () => null;
    }
}

class TestRescuedMercureEvent extends TestSynchronousMercureUniqueEvent implements ShouldRescue
{
}

class TestForwardedEvent implements ShouldBroadcast
{
    public string $queue = 'broadcast-queue';

    /**
     * Get the channels the event should broadcast on.
     *
     * @return Channel[]|string[]
     */
    public function broadcastOn(): array
    {
        return [];
    }
}

class TestEventOnMercureAndLog extends TestEvent
{
    /**
     * Get the connections used to broadcast the event.
     */
    public function broadcastConnections(): array
    {
        return ['mercure', 'log'];
    }
}

class TestEventNow implements ShouldBroadcastNow
{
    /**
     * Get the channels the event should broadcast on.
     *
     * @return Channel[]|string[]
     */
    public function broadcastOn(): array
    {
        return [];
    }
}

enum TestEventNowEnum implements ShouldBroadcastNow
{
    case Created;

    public function broadcastOn(): array
    {
        return [];
    }
}

enum TestEventEnum implements ShouldBroadcast
{
    case Created;

    public function broadcastOn(): array
    {
        return [];
    }
}

class TestEventUnique implements ShouldBroadcast, ShouldBeUnique
{
    /**
     * Get the channels the event should broadcast on.
     *
     * @return Channel[]|string[]
     */
    public function broadcastOn(): array
    {
        return [];
    }
}

enum TestEventUniqueEnum implements ShouldBroadcast, ShouldBeUnique
{
    case Created;

    public function broadcastOn(): array
    {
        return [];
    }
}

class CloneCountingBroadcastEvent extends TestEvent
{
    public static int $clones = 0;

    public function __clone(): void
    {
        ++static::$clones;
    }
}

class CloneCountingUniqueBroadcastEvent extends CloneCountingBroadcastEvent implements ShouldBeUnique
{
}

class TestEventUniqueWithIdProperty extends TestEventUnique
{
    public string $uniqueId = 'unique-id-property';
}

class TestEventUniqueWithIdMethod extends TestEventUnique
{
    public function uniqueId(): string
    {
        return 'unique-id-method';
    }
}

#[UniqueFor(60)]
class TestEventWithUniqueForAttribute extends TestEvent
{
}

class TestEventUniqueWithInheritedUniqueFor extends TestEventWithUniqueForAttribute implements ShouldBeUnique
{
}

class TestEventUniqueWithNullableCache extends TestEventUnique
{
    public function uniqueVia(): ?Cache
    {
        return null;
    }
}

class TestEventUniqueRescue extends TestEventUnique implements ShouldRescue
{
}

class TestEventRescue implements ShouldBroadcast, ShouldRescue
{
    public function broadcastOn(): array
    {
        return [];
    }
}

class TestEventNowRescue implements ShouldBroadcastNow, ShouldRescue
{
    public function broadcastOn(): array
    {
        return [];
    }
}

class ManagerUserAuthenticationBroadcaster extends BaseBroadcaster
{
    public function __construct(
        protected ContainerContract $container
    ) {
    }

    public function auth(Request $request): mixed
    {
        return null;
    }

    public function validAuthenticationResponse(Request $request, mixed $result): mixed
    {
        return null;
    }

    public function broadcast(array $channels, string $event, array $payload = []): void
    {
    }
}

class ManagerCustomBroadcastCreator
{
    public function __construct(
        protected Broadcaster $driver,
    ) {
    }

    public function __invoke(): Broadcaster
    {
        return $this->driver;
    }
}

enum BroadcastUnitIdentifier
{
    case Primary;
}

enum BroadcastIntegerIdentifier: int
{
    case Primary = 1;
    case Zero = 0;
}
