<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb\Servers\Hypervel\Scaling;

use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\CoordinatorManager;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Pool\ConnectionLease;
use Hypervel\Database\Pool\ConnectionLeaseState;
use Hypervel\Database\Pool\PoolManager as DatabasePoolManager;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Engine\Exceptions\CoroutineCreateException;
use Hypervel\Redis\Pool\PoolManager;
use Hypervel\Redis\Pool\RedisPool;
use Hypervel\Redis\RedisProxy;
use Hypervel\Redis\RedisSentinelFactory;
use Hypervel\Redis\Subscriber\Message;
use Hypervel\Redis\Subscriber\Subscriber;
use Hypervel\Reverb\Contracts\Logger;
use Hypervel\Reverb\Loggers\Log;
use Hypervel\Reverb\Servers\Hypervel\Contracts\PubSubIncomingMessageHandler;
use Hypervel\Reverb\Servers\Hypervel\Scaling\RedisPubSubProvider;
use Hypervel\Support\Facades\DB;
use Hypervel\Tests\Redis\Fixtures\PhpRedisConnectionStub;
use Hypervel\Tests\Reverb\ReverbTestCase;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Matching\Argument;
use JsonException;
use Override;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use Redis;
use RuntimeException;
use Swoole\Coroutine as SwooleCoroutine;
use Swoole\Coroutine\CanceledException;
use WeakReference;

use function Hypervel\Coroutine\go;
use function is_int;
use function json_decode;
use function usleep;

class RedisPubSubProviderTest extends ReverbTestCase
{
    protected Logger $logger;

    /**
     * Give the subscriber and other borrowers a single shared slot.
     */
    #[Override]
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('database.connections.subscriber', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'pool' => ['testing_enabled' => true, 'max_connections' => 1],
        ]);
    }

    /**
     * Set up the test logger.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->logger = Double::for(Logger::class)->strict();
        $this->logger->allows('info');
        $this->logger->allows('error');
        $this->app->instance(Logger::class, $this->logger);
        Log::flushState();
    }

    #[RunInSeparateProcess]
    public function testSpawnFailureRollsBackTheLifecycleOwner(): void
    {
        SwooleCoroutine::set(['max_coroutine' => 1]);

        $redis = Double::for(RedisProxy::class)->strict();
        $redis->expects('subscriber')->never();
        $provider = $this->provider($redis);

        try {
            $provider->connect();
            $this->fail('Expected lifecycle coroutine creation to fail.');
        } catch (CoroutineCreateException) {
            $this->assertFalse($provider->runningForTest());
        }
    }

    public function testCallerCancellationDuringStartupReportingLeavesTheLifecycleChildInControl(): void
    {
        $handler = Double::for(ExceptionHandler::class)->strict();
        $this->app->instance(ExceptionHandler::class, $handler);
        $hookFailure = new RuntimeException('The startup hook failed.');
        $reportStarted = new Channel(1);
        $releaseReport = new Channel(1);
        $parentCoroutineId = null;
        $parentCancellation = null;
        $childCoroutineId = null;
        $subscriber = $this->subscriber();
        $redis = Double::for(RedisProxy::class)->strict();
        $provider = $this->provider($redis);

        $handler->expects('report')
            ->with(Argument::same($hookFailure))
            ->resolves(static function () use ($reportStarted, $releaseReport, &$childCoroutineId): void {
                $childCoroutineId = EngineCoroutine::id();
                $reportStarted->push(true);
                $releaseReport->pop();
            });
        Coroutine::afterCreated(static function () use ($hookFailure): void {
            throw $hookFailure;
        });
        $subscriber->expects('subscribe')->with('reverb')->resolves(function () use ($provider): void {
            $provider->disconnect();
        });
        $this->expectSubscriberClose($subscriber);
        $redis->expects('subscriber')->returns($subscriber);

        $canceller = EngineCoroutine::create(static function () use ($reportStarted, &$parentCoroutineId): void {
            $reportStarted->pop();

            if (is_int($parentCoroutineId)) {
                EngineCoroutine::cancelById($parentCoroutineId, throwException: true);
            }
        });

        $parent = EngineCoroutine::create(function () use ($provider, &$parentCoroutineId, &$parentCancellation): void {
            $parentCoroutineId = EngineCoroutine::id();

            try {
                $provider->connect();
            } catch (CanceledException $exception) {
                $parentCancellation = $exception;
            }
        });

        try {
            $this->assertInstanceOf(CanceledException::class, $parentCancellation);
            $this->assertTrue($provider->runningForTest());
            $this->assertFalse($subscriber->closed);
        } finally {
            $releaseReport->push(true, 0.001);
            $provider->disconnect();

            if (is_int($childCoroutineId)) {
                Coroutine::join([$childCoroutineId], 1);
            }
        }

        $this->assertFalse($provider->runningForTest());
        $this->assertTrue($subscriber->closed);
        $this->assertFalse(Coroutine::exists($parent->getId()));
        $this->assertFalse(Coroutine::exists($canceller->getId()));
    }

    public function testDuplicateConnectCallsRetainOneLifecycleOwner(): void
    {
        $provider = $this->listeningProvider(new Channel(1));

        $provider->connect();
        $provider->connect();

        $this->assertTrue($provider->runningForTest());

        $provider->disconnect();
        $this->waitUntilStopped($provider);
    }

    public function testConnectionFailuresContinuePastTheOldRetryLimitAndAreLoggedAtABoundedRate(): void
    {
        $redis = Double::for(RedisProxy::class)->strict();
        $provider = $this->provider($redis);
        $attempts = 0;
        $redis->expects('subscriber')->times(61)->resolves(
            function () use (&$attempts, $provider): never {
                ++$attempts;

                if ($attempts === 61) {
                    $provider->disconnect();
                }

                throw new RuntimeException('redis unavailable');
            },
        );

        $provider->connect();
        $this->waitUntilStopped($provider);

        $this->assertSame(61, $attempts);
        $this->logger->received('error')
            ->with('Redis connection failed: redis unavailable')
            ->times(2);
    }

    #[TestWith([false], 'disconnect')]
    #[TestWith([true], 'worker exit')]
    public function testStoppingDuringSubscriptionDoesNotCommitOrRetry(bool $workerExit): void
    {
        $subscriber = $this->subscriber();
        $redis = Double::for(RedisProxy::class)->strict();
        $provider = $this->provider($redis);
        $subscriber->expects('subscribe')->with('reverb')->resolves(
            function () use ($provider, $workerExit): void {
                if ($workerExit) {
                    CoordinatorManager::until(Constants::WORKER_EXIT)->resume();
                } else {
                    $provider->disconnect();
                }
            },
        );
        $this->expectSubscriberClose($subscriber);
        $redis->expects('subscriber')->returns($subscriber);

        $provider->connect();
        $this->waitUntilStopped($provider);

        $this->assertNull($provider->subscriberForTest());
        $this->assertTrue($subscriber->closed);
        $this->logger->received('info')->never();
        $this->assertSame(0, $provider->retryWaits);
    }

    public function testWorkerExitDuringConsumptionSkipsTheRetryWait(): void
    {
        $messages = new Channel(1);
        $provider = $this->listeningProvider($messages);
        $provider->connect();

        try {
            $this->assertTrue($messages->hasWaitingConsumers());
            CoordinatorManager::until(Constants::WORKER_EXIT)->resume();
            $messages->close();
            $this->waitUntilStopped($provider);
            $this->assertSame(0, $provider->retryWaits);
        } finally {
            $provider->disconnect();
        }
    }

    public function testSubscriberReleasesTheExceptionAndTheLoggersDatabaseSessionBeforeRetrying(): void
    {
        $previous = null;
        $redis = Double::for(RedisProxy::class)->strict();
        $redis->expects('subscriber')->resolves(static function () use (&$previous): never {
            $failure = new RuntimeException('Redis unavailable');
            $previous = WeakReference::create($failure);

            throw $failure;
        });
        $logger = Double::for(Logger::class)->strict();
        $logger->expects('error')->resolves(static function (): void {
            DB::connection('subscriber')->selectOne('select 1');
        });
        $this->app->instance(Logger::class, $logger);
        $provider = $this->provider($redis);
        $provider->useRealRetryWait = true;
        $provider->connect();

        try {
            for ($attempt = 0; $attempt < 1000 && $provider->retryWaits === 0; ++$attempt) {
                usleep(1000);
            }

            $this->assertSame(1, $provider->retryWaits);
            $this->assertTrue($provider->runningForTest());
            $this->assertSame(0, $this->app->make(DatabasePoolManager::class)->pool('subscriber')->getBorrowedCount());
            $this->assertNull($previous->get());
        } finally {
            CoordinatorManager::until(Constants::WORKER_EXIT)->resume();
            $provider->disconnect();
            $this->waitUntilStopped($provider);
        }
    }

    public function testTransportFailureClosesTheCommittedSubscriberAndRecovers(): void
    {
        $failedMessages = Double::for(Channel::class)->strict();
        $failedMessages->expects('isEmpty')->returns(true);
        $failedMessages->expects('pop')->throws(new RuntimeException('connection lost'));
        $failedSubscriber = $this->subscriber($failedMessages);
        $failedSubscriber->expects('subscribe')->with('reverb');
        $this->expectSubscriberClose($failedSubscriber);

        $recoveredSubscriber = $this->subscriber();
        $redis = Double::for(RedisProxy::class)->strict();
        $provider = $this->provider($redis);
        $recoveredSubscriber->expects('subscribe')->with('reverb')->resolves(
            function () use ($provider): void {
                $provider->disconnect();
            },
        );
        $this->expectSubscriberClose($recoveredSubscriber);
        $redis->expects('subscriber')->times(2)->returns($failedSubscriber, $recoveredSubscriber);

        $provider->connect();
        $this->waitUntilStopped($provider);

        $this->assertTrue($failedSubscriber->closed);
        $this->assertTrue($recoveredSubscriber->closed);
        $this->logger->received('error')
            ->with('Redis connection failed: connection lost')
            ->times(1);
    }

    public function testKeepsHandlingMessagesAfterOneFails(): void
    {
        $messages = new Channel(2);
        $messages->push(new Message('prefix:reverb', ''));
        $messages->push(new Message('prefix:reverb', '{"type":"message"}'));
        $provider = $this->listeningProvider($messages);
        $handled = [];
        $provider->messageHandlerForTest()
            ->expects('handle')
            ->times(2)
            ->resolves(function (string $payload) use ($provider, &$handled): void {
                $handled[] = json_decode($payload, associative: true, flags: JSON_THROW_ON_ERROR);

                $provider->disconnect();
            });
        $exceptionHandler = Double::for(ExceptionHandler::class)->strict();
        $exceptionHandler->expects('report')->with(Argument::type(JsonException::class));
        $this->app->instance(ExceptionHandler::class, $exceptionHandler);

        $provider->connect();
        $this->waitUntilStopped($provider);

        $this->assertSame([['type' => 'message']], $handled);
        $this->logger->received('error')->never();
    }

    public function testSubscriberReusesTheSessionForABurstAndReleasesItBeforeWaiting(): void
    {
        $messages = new Channel(2);
        $messages->push(new Message('prefix:reverb', 'first'));
        $last = new Message('prefix:reverb', 'second');
        $previous = WeakReference::create($last);
        $messages->push($last);
        unset($last);

        $provider = $this->listeningProvider($messages);
        $pool = $this->app->make(DatabasePoolManager::class)->pool('subscriber');
        $borrowed = [];
        $provider->messageHandlerForTest()->expects('handle')->times(2)
            ->resolves(static function (string $payload) use ($pool, &$borrowed): void {
                $borrowed[] = $pool->getBorrowedCount();
                DB::connection('subscriber')->selectOne('select 1');

                if ($payload === 'second') {
                    throw new RuntimeException('message failed');
                }
            });
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::type(RuntimeException::class));
        $this->app->instance(ExceptionHandler::class, $handler);

        $provider->connect();
        try {
            for ($attempt = 0; $attempt < 1000 && ! $messages->hasWaitingConsumers(); ++$attempt) {
                usleep(1000);
            }

            $this->assertTrue($messages->hasWaitingConsumers());
            $this->assertSame([0, 1], $borrowed);
            $this->assertSame(0, $pool->getBorrowedCount());
            $this->assertNull($previous->get());

            $ignored = new Message('other', 'ignored');
            $previous = WeakReference::create($ignored);
            $messages->push($ignored);
            unset($ignored);
            $this->assertNull($previous->get());
        } finally {
            $provider->disconnect();
            $this->waitUntilStopped($provider);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOnlyCancellationStopsTheSubscriberOnDatabaseReleaseFailure(bool $canceled): void
    {
        $messages = new Channel(1);
        $messages->push(new Message('prefix:reverb', 'query'));
        $provider = $this->listeningProvider($messages);
        $pool = $this->app->make(DatabasePoolManager::class)->pool('subscriber');
        $failure = $canceled ? new CanceledException : new RuntimeException('release failed');
        $detached = false;
        $lease = Double::for(ConnectionLease::class)->strict();
        $lease->expects('releaseIfIdle')
            ->times($canceled ? 1 : 2)
            ->resolves(static function () use (&$detached, $failure): void {
                if (! $detached) {
                    $detached = true;

                    throw $failure;
                }
            });
        $provider->messageHandlerForTest()->expects('handle')->resolves(static function () use ($lease): void {
            $state = new ConnectionLeaseState;
            $state->leases['broken'] = $lease;
            CoroutineContext::set(ConnectionLeaseState::CONTEXT_KEY, $state);
        });
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')
            ->with(Argument::same($failure))
            ->times($canceled ? 0 : 1)
            ->resolves(static function (): void {
                DB::connection('subscriber')->selectOne('select 1');
            });
        $this->app->instance(ExceptionHandler::class, $handler);

        $provider->connect();
        try {
            if (! $canceled) {
                for ($attempt = 0; $attempt < 1000 && ! $messages->hasWaitingConsumers(); ++$attempt) {
                    usleep(1000);
                }
            }

            $this->assertSame(! $canceled, $messages->hasWaitingConsumers());
            $this->assertSame(! $canceled, $provider->runningForTest());
            $this->assertSame(0, $pool->getBorrowedCount());
            $this->logger->received('error')->never();
        } finally {
            $provider->disconnect();
            $this->waitUntilStopped($provider);
        }
    }

    #[TestWith([false], 'message failure')]
    #[TestWith([true], 'database release failure')]
    public function testCancellationDuringExceptionReportingStopsTheSubscriber(bool $duringRelease): void
    {
        $messages = new Channel(1);
        $messages->push(new Message('prefix:reverb', 'query'));
        $provider = $this->listeningProvider($messages);
        $failure = new RuntimeException('Subscriber failure.');
        $cancellation = new CanceledException('Reporting canceled.');

        if ($duringRelease) {
            $lease = Double::for(ConnectionLease::class)->strict();
            $lease->expects('releaseIfIdle')->throws($failure);
            $provider->messageHandlerForTest()->expects('handle')->resolves(static function () use ($lease): void {
                $state = new ConnectionLeaseState;
                $state->leases['broken'] = $lease;
                CoroutineContext::set(ConnectionLeaseState::CONTEXT_KEY, $state);
            });
        } else {
            $provider->messageHandlerForTest()->expects('handle')->throws($failure);
        }

        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')
            ->with(Argument::same($failure))
            ->throws($cancellation);
        $this->app->instance(ExceptionHandler::class, $handler);

        $provider->connect();
        try {
            $this->waitUntilStopped($provider);
            $this->assertFalse($messages->hasWaitingConsumers());
            $this->logger->received('error')->never();
        } finally {
            $provider->disconnect();
            $this->waitUntilStopped($provider);
        }
    }

    #[TestWith([false], 'cancel the message wait')]
    #[TestWith([true], 'handler cleanup throws during cancellation')]
    public function testCancelingTheSubscriberStopsDeliveryWithoutReconnecting(bool $duringHandler): void
    {
        $messages = new Channel(1);
        $messages->push(new Message('prefix:reverb', 'ready'));
        $provider = $this->listeningProvider($messages);
        $gate = new Channel(1);
        $id = null;
        $cleanup = new RuntimeException('Handler cleanup failed.');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($cleanup))->times($duringHandler ? 1 : 0);
        $this->app->instance(ExceptionHandler::class, $handler);
        $provider->messageHandlerForTest()->expects('handle')->resolves(static function () use (&$id, $duringHandler, $gate, $cleanup): void {
            $id = Coroutine::id();
            if ($duringHandler) {
                try {
                    $gate->pop(2);
                } finally {
                    throw $cleanup;
                }
            }
        });

        $provider->connect();
        try {
            $this->assertTrue(EngineCoroutine::cancelById($id, throwException: $duringHandler));
            if ($duringHandler) {
                $this->assertInstanceOf(CanceledException::class, $cleanup->getPrevious());
            }
            $this->assertFalse($provider->runningForTest());
            $this->logger->received('error')->never();
        } finally {
            $provider->disconnect();
            $this->waitUntilStopped($provider);
        }
    }

    public function testRetryWaitStopsWhenCanceled(): void
    {
        $provider = $this->provider(Double::for(RedisProxy::class)->strict());
        $provider->useRealRetryWait = true;
        $result = new Channel(1);
        $id = go(fn () => $result->push($provider->waitBeforeRetryForTest()));

        $this->assertTrue(EngineCoroutine::cancelById($id));
        $this->assertTrue($result->pop(1));
    }

    public function testRetryWaitWakesWhenTheWorkerExits(): void
    {
        $provider = $this->provider(Double::for(RedisProxy::class)->strict());
        $provider->useRealRetryWait = true;
        $result = new Channel(1);

        go(fn () => $result->push($provider->waitBeforeRetryForTest()));
        usleep(1000);
        CoordinatorManager::until(Constants::WORKER_EXIT)->resume();

        $this->assertTrue($result->pop(1));
    }

    public function testPublishUsesIndependentRedisConnectionWithoutSubscriber(): void
    {
        [$redis, $client] = $this->publishingConnection();
        $client->expects('publish')->with('reverb', '{"id":1}')->returns(3);
        $provider = $this->provider($redis);

        $this->assertSame(3, $provider->publish(['id' => 1]));
        $this->assertNull($provider->subscriberForTest());
    }

    public function testPublishFailureDoesNotRetainThePayload(): void
    {
        $failure = new RuntimeException('redis unavailable');
        [$redis, $client] = $this->publishingConnection();
        $client->expects('publish')
            ->with('reverb', '{"id":1}')
            ->throws($failure);
        $client->expects('publish')
            ->with('reverb', '{"id":2}')
            ->returns(1);
        $provider = $this->provider($redis);

        try {
            $provider->publish(['id' => 1]);
            $this->fail('Expected Redis publishing to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(1, $provider->publish(['id' => 2]));
    }

    public function testPublishPropagatesEncodingFailureWithoutCallingRedis(): void
    {
        [$redis, $client] = $this->publishingConnection();
        $client->expects('publish')->never();
        $provider = $this->provider($redis);

        $this->expectException(JsonException::class);

        $provider->publish(['invalid' => NAN]);
    }

    /**
     * Create a publishing connection through the real native forwarding path.
     *
     * @return array{RedisProxy, DoubleInterface&Redis}
     */
    protected function publishingConnection(): array
    {
        $client = Double::for(Redis::class)->strict();
        $client->allows('getMode')->returns(Redis::ATOMIC);
        $connection = Double::for((new PhpRedisConnectionStub)->setActiveConnection($client))->passthru();
        $connection->allows('release');
        $pool = Double::for(RedisPool::class)->strict();
        $pool->allows('borrow')->returns($connection);
        $manager = Double::for(new PoolManager(new Container))->passthru();
        $manager->allows('pool')->with('reverb')->returns($pool);

        return [new RedisProxy($manager, 'reverb', new RedisSentinelFactory), $client];
    }

    /**
     * Prepare one subscription backed by a real message channel.
     */
    private function listeningProvider(Channel $messages): RedisPubSubProviderProbe
    {
        $subscriber = $this->subscriber($messages);
        $subscriber->expects('subscribe')->with('reverb');
        $this->expectSubscriberClose($subscriber, $messages);
        $redis = Double::for(RedisProxy::class)->strict();
        $redis->expects('subscriber')->returns($subscriber);
        $provider = $this->provider($redis);
        $provider->useRealRetryWait = true;

        return $provider;
    }

    /**
     * Create a subscriber lifecycle probe.
     */
    protected function provider(RedisProxy $redis): RedisPubSubProviderProbe
    {
        return new RedisPubSubProviderProbe(
            Double::for(PubSubIncomingMessageHandler::class)->strict(),
            $redis,
            'reverb',
        );
    }

    /**
     * Create a subscriber with controlled lifecycle state.
     */
    protected function subscriber(?Channel $messages = null): Subscriber
    {
        $subscriber = Double::for(Subscriber::class)->strict();
        $subscriber->prefix = 'prefix:';
        $subscriber->closed = false;

        if ($messages !== null) {
            $subscriber->allows('channel')->returns($messages);
        }

        return $subscriber;
    }

    /**
     * Expect subscriber cleanup and close its message channel.
     */
    protected function expectSubscriberClose(Subscriber $subscriber, ?Channel $messages = null): void
    {
        $subscriber->expects('close')->resolves(function () use ($subscriber, $messages): void {
            $subscriber->closed = true;
            $messages?->close();
        });
    }

    /**
     * Wait for the subscriber lifecycle to finish.
     */
    protected function waitUntilStopped(RedisPubSubProviderProbe $provider): void
    {
        for ($attempt = 0; $attempt < 1000 && $provider->runningForTest(); ++$attempt) {
            usleep(1000);
        }

        $this->assertFalse($provider->runningForTest(), 'The Redis subscriber lifecycle did not stop.');
    }
}

class RedisPubSubProviderProbe extends RedisPubSubProvider
{
    public bool $useRealRetryWait = false;

    public int $retryWaits = 0;

    /**
     * Return the committed subscriber.
     */
    public function subscriberForTest(): ?Subscriber
    {
        return $this->subscriber;
    }

    /**
     * Determine whether the lifecycle is running.
     */
    public function runningForTest(): bool
    {
        return $this->running;
    }

    /**
     * Return the incoming message handler.
     */
    public function messageHandlerForTest(): PubSubIncomingMessageHandler
    {
        return $this->messageHandler;
    }

    /**
     * Wait for the next retry.
     */
    public function waitBeforeRetryForTest(): bool
    {
        return $this->waitBeforeRetry();
    }

    /**
     * Skip retry delays unless the test exercises the real wait.
     */
    protected function waitBeforeRetry(): bool
    {
        ++$this->retryWaits;

        return $this->useRealRetryWait
            ? parent::waitBeforeRetry()
            : false;
    }
}
