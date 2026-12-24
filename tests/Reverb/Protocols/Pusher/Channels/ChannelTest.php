<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb\Protocols\Pusher\Channels;

use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\WaitTimeoutException;
use Hypervel\Coroutine\Waiter;
use Hypervel\Reverb\Connection;
use Hypervel\Reverb\Contracts\ApplicationProvider;
use Hypervel\Reverb\Contracts\WebSocketConnection;
use Hypervel\Reverb\Events\MessageSent;
use Hypervel\Reverb\Protocols\Pusher\Channels\Channel;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelConnectionManager;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Hypervel\Reverb\Protocols\Pusher\EventHandler;
use Hypervel\Reverb\Protocols\Pusher\Managers\ArrayChannelConnectionManager;
use Hypervel\Reverb\Protocols\Pusher\Managers\ScopedChannelManager;
use Hypervel\Reverb\Protocols\Pusher\Server;
use Hypervel\Reverb\Servers\Hypervel\Contracts\SharedState;
use Hypervel\Reverb\Servers\Hypervel\Scaling\SubscriptionResult;
use Hypervel\Reverb\Webhooks\Jobs\WebhookDeliveryJob;
use Hypervel\Support\Facades\Queue;
use Hypervel\Tests\Reverb\Fixtures\FakeConnection;
use Hypervel\Tests\Reverb\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\Channel as CoroutineChannel;

use function array_replace;
use function array_slice;
use function Hypervel\Coroutine\go;

class ChannelTest extends TestCase
{
    protected FakeConnection $connection;

    protected ChannelConnectionManager $channelConnectionManager;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new FakeConnection;
        $this->channelConnectionManager = new ArrayChannelConnectionManager;
        $this->app->bind(ChannelConnectionManager::class, fn () => $this->channelConnectionManager);
    }

    public function testCanSubscribeAConnectionToAChannel(): void
    {
        $channel = new Channel('test-channel');

        $channel->subscribe($this->connection);

        $this->assertTrue($channel->subscribed($this->connection));
    }

    public function testCanUnsubscribeAConnectionFromAChannel(): void
    {
        $channel = new Channel('test-channel');

        $channel->subscribe($this->connection);
        $channel->unsubscribe($this->connection);

        $this->assertFalse($channel->subscribed($this->connection));
    }

    public function testRemovesAChannelWhenNoSubscribersRemain(): void
    {
        $scopedManager = Double::for(ScopedChannelManager::class)->strict();
        $scopedManager->allows('remove');
        $channelManager = Double::for(ChannelManager::class)->strict();
        $channelManager->allows('for')->returns($scopedManager);
        $this->app->singleton(ChannelManager::class, fn () => $channelManager);

        $channel = new Channel('test-channel');

        $channel->subscribe($this->connection);
        $channel->unsubscribe($this->connection);

        $scopedManager->received('remove')->times(1)
            ->with(Argument::same($channel));
    }

    public function testDuplicateSubscribeAndNonmemberUnsubscribeDoNotPublishSharedState(): void
    {
        $sharedState = Double::for(SharedState::class)->strict();
        $sharedState->expects('subscribe')
            ->returns(new SubscriptionResult(false, false, false, false, 1));
        $sharedState->expects('unsubscribe')->never();
        $this->app->instance(SharedState::class, $sharedState);

        $channel = new Channel('test-channel');
        $otherConnection = new FakeConnection;

        $channel->subscribe($this->connection);
        $channel->subscribe($this->connection);
        $channel->unsubscribe($otherConnection);

        $this->assertCount(1, $channel->connections());
        $this->assertTrue($channel->subscribed($this->connection));
    }

    public function testSharedSubscribeFailureDoesNotPublishLocalMembership(): void
    {
        $sharedState = Double::for(SharedState::class)->strict();
        $sharedState->expects('subscribe')->throws(new RuntimeException('subscribe failed'));
        $this->app->instance(SharedState::class, $sharedState);

        $channel = $this->channels()->findOrCreate('test-channel');

        $this->expectException(RuntimeException::class);

        try {
            $channel->subscribe($this->connection);
        } finally {
            $this->assertFalse($channel->subscribed($this->connection));
            $this->assertNull($this->channels()->find('test-channel'));
        }
    }

    #[TestWith([false], 'explicit unsubscribe')]
    #[TestWith([true], 'disconnect')]
    public function testSharedUnsubscribeFailureRetainsOnlyLiveConnections(bool $disconnect): void
    {
        $channel = $this->channels()->findOrCreate('test-channel');
        $channel->subscribe($this->connection);

        $failure = new RuntimeException('unsubscribe failed');
        $sharedState = Double::for(SharedState::class)->strict();
        $sharedState->expects('unsubscribe')->throws($failure);
        $this->app->instance(SharedState::class, $sharedState);

        try {
            if ($disconnect) {
                $this->connection->markEstablished();
                $this->app->make(Server::class)->close($this->connection);
            } else {
                $channel->unsubscribe($this->connection);
            }
        } catch (RuntimeException $caught) {
        }

        $this->assertSame($failure, $caught ?? null);
        $this->assertSame(! $disconnect, $channel->subscribed($this->connection));
        $this->assertSame($disconnect ? [] : ['test-channel'], $this->connection->channels());
        $this->assertSame($disconnect ? null : $channel, $this->channels()->find('test-channel'));
    }

    public function testPendingJoinKeepsAnOtherwiseEmptyChannelDiscoverable(): void
    {
        $channel = $this->channels()->findOrCreate('test-channel');
        $channel->subscribe($this->connection);

        $joiningConnection = new FakeConnection;
        $joinStarted = new CoroutineChannel(1);
        $releaseJoin = new CoroutineChannel(1);
        $joinFinished = new CoroutineChannel(1);
        $sharedState = Double::for(SharedState::class)->strict();
        $sharedState->expects('subscribe')
            ->resolves(function () use ($joinStarted, $releaseJoin): SubscriptionResult {
                $joinStarted->push(true);
                $releaseJoin->pop();

                return new SubscriptionResult(false, false, false, false, 1);
            });
        $sharedState->expects('unsubscribe')
            ->returns(new SubscriptionResult(false, false, false, false, 0));
        $this->app->instance(SharedState::class, $sharedState);

        go(function () use ($channel, $joiningConnection, $joinFinished): void {
            $channel->subscribe($joiningConnection);
            $joinFinished->push(true);
        });

        $joinStarted->pop();
        $channel->unsubscribe($this->connection);

        $this->assertSame($channel, $this->channels()->find('test-channel'));
        $this->assertEmpty($channel->connections());

        $releaseJoin->push(true);

        $this->assertTrue($joinFinished->pop(1));
        $this->assertTrue($channel->subscribed($joiningConnection));
        $this->assertSame($channel, $this->channels()->find('test-channel'));
    }

    public function testFailedPendingJoinReclaimsTheIdleChannel(): void
    {
        $channel = $this->channels()->findOrCreate('test-channel');
        $joinStarted = new CoroutineChannel(1);
        $releaseJoin = new CoroutineChannel(1);
        $joinFailed = new CoroutineChannel(1);
        $sharedState = Double::for(SharedState::class)->strict();
        $sharedState->expects('subscribe')
            ->resolves(function () use ($joinStarted, $releaseJoin): never {
                $joinStarted->push(true);
                $releaseJoin->pop();

                throw new RuntimeException('subscribe failed');
            });
        $this->app->instance(SharedState::class, $sharedState);

        go(function () use ($channel, $joinFailed): void {
            try {
                $channel->subscribe($this->connection);
            } catch (RuntimeException) {
                $joinFailed->push(true);
            }
        });

        $joinStarted->pop();

        $this->assertSame($channel, $this->channels()->find('test-channel'));

        $releaseJoin->push(true);

        $this->assertTrue($joinFailed->pop(1));
        $this->assertNull($this->channels()->find('test-channel'));
    }

    public function testCanBroadcastToAllConnectionsOfAChannel(): void
    {
        $channel = new Channel('test-channel');
        $connections = static::factory(3);

        foreach ($connections as $connection) {
            $this->channelConnectionManager->add($connection->connection(), []);
        }

        $channel->broadcast(['foo' => 'bar']);

        collect($connections)->each(fn ($connection) => $connection->assertReceived(['foo' => 'bar']));
    }

    public function testTimedOutSendListenerStopsDeliveryToLaterConnections(): void
    {
        $app = $this->app->make(ApplicationProvider::class)->findByKey('reverb-key');
        $transport = Double::for(WebSocketConnection::class)->strict();
        $transport->allows('id')->returns(42);
        $transport->expects('send')->with('{"foo":"bar"}');
        $first = new Connection($transport, $app, null);
        $second = new FakeConnection;
        $this->channelConnectionManager->add($first, []);
        $this->channelConnectionManager->add($second, []);
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->never();
        $this->app->instance(ExceptionHandler::class, $handler);
        $this->app->make('events')->listen(MessageSent::class, static function (): void {
            Coroutine::sleep(1);
        });
        $channel = new Channel('test-channel');
        $caught = null;

        try {
            (new Waiter(0.01))->wait(fn () => $channel->broadcast(['foo' => 'bar']));
        } catch (WaitTimeoutException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(WaitTimeoutException::class, $caught);
        $second->assertNothingReceived();
    }

    public function testBroadcastDispatchesMessageSentForEachRecipient(): void
    {
        $app = $this->app->make(ApplicationProvider::class)->findByKey('reverb-key');
        $connections = [];

        foreach ([41, 42] as $id) {
            $transport = Double::for(WebSocketConnection::class)->strict();
            $transport->allows('id')->returns($id);
            $transport->expects('send')->with('{"foo":"bar"}');
            $this->channelConnectionManager->add($connections[] = new Connection($transport, $app, null), []);
        }

        $sent = [];
        $this->app->make('events')->listen(MessageSent::class, static function (MessageSent $event) use (&$sent): void {
            $sent[] = [$event->connection, $event->message];
        });

        (new Channel('test-channel'))->broadcast(['foo' => 'bar']);

        $this->assertSame([[$connections[0], '{"foo":"bar"}'], [$connections[1], '{"foo":"bar"}']], $sent);
    }

    public function testBroadcastCallsASendOverrideOnAConnectionSubclass(): void
    {
        $app = $this->app->make(ApplicationProvider::class)->findByKey('reverb-key');
        $transport = Double::for(WebSocketConnection::class)->strict();
        $transport->allows('id')->returns(42);
        $transport->expects('send')->never();
        $connection = new class($transport, $app, null) extends Connection {
            /** @var list<string> */
            public array $sent = [];

            /**
             * Record the message in place of sending it.
             */
            public function send(string $message): void
            {
                $this->sent[] = $message;
            }
        };
        $this->channelConnectionManager->add($connection, []);

        (new Channel('test-channel'))->broadcast(['foo' => 'bar']);

        $this->assertSame(['{"foo":"bar"}'], $connection->sent);
    }

    public function testBroadcastAttemptsEveryConnectionAndReportsTheFirstFailure(): void
    {
        $firstFailure = new RuntimeException('first send failed');
        $secondFailure = new RuntimeException('second send failed');
        $failingConnection = static fn (RuntimeException $failure): FakeConnection => new class($failure) extends FakeConnection {
            public bool $attempted = false;

            /**
             * Create a connection with a configured send failure.
             */
            public function __construct(private RuntimeException $failure)
            {
                parent::__construct();
            }

            /**
             * Record the send attempt and throw its configured failure.
             */
            public function send(string $message): void
            {
                $this->attempted = true;

                throw $this->failure;
            }
        };
        $first = $failingConnection($firstFailure);
        $middle = new FakeConnection;
        $second = $failingConnection($secondFailure);
        $last = new FakeConnection;
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($firstFailure));
        $this->app->instance(ExceptionHandler::class, $handler);

        foreach ([$first, $middle, $second, $last] as $connection) {
            $this->channelConnectionManager->add($connection, []);
        }

        (new Channel('test-channel'))->broadcast(['foo' => 'bar']);

        $this->assertTrue($first->attempted);
        $this->assertTrue($second->attempted);
        $middle->assertReceived(['foo' => 'bar']);
        $last->assertReceived(['foo' => 'bar']);
    }

    public function testDoesNotBroadcastToTheConnectionSendingTheMessage(): void
    {
        $channel = new Channel('test-channel');
        $connections = static::factory(3);

        foreach ($connections as $connection) {
            $this->channelConnectionManager->add($connection->connection(), []);
        }

        $channel->broadcast(['foo' => 'bar'], collect($connections)->first()->connection());

        collect($connections)->first()->assertNothingReceived();
        collect(array_slice($connections, -2))->each(fn ($connection) => $connection->assertReceived(['foo' => 'bar']));
    }

    // ── Subscription count webhook ────────────────────────────────────

    public function testSubscribeFiresSubscriptionCountWebhook(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => [],
            'subscription_count' => true,
        ]));

        $this->subscribeConnection('test-channel');

        Queue::assertPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            $event = $job->payload->events[0];

            return $event['name'] === 'subscription_count'
                && $event['channel'] === 'test-channel'
                && $event['subscription_count'] === 1;
        });
    }

    public function testUnsubscribeFiresSubscriptionCountWebhook(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => [],
            'subscription_count' => true,
            'disconnect_smoothing_ms' => 0,
        ]));

        $connection1 = $this->subscribeConnection('test-channel');
        $connection2 = $this->subscribeConnection('test-channel');

        // Reset to isolate the unsubscribe webhook
        Queue::fake();

        $this->channels()->find('test-channel')->unsubscribe($connection1);

        Queue::assertPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            $event = $job->payload->events[0];

            return $event['name'] === 'subscription_count'
                && $event['subscription_count'] === 1;
        });
    }

    public function testSubscriptionCountNotFiredWhenOptInIsFalse(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => [],
            'subscription_count' => false,
        ]));

        $this->subscribeConnection('test-channel');

        Queue::assertNotPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            return $job->payload->events[0]['name'] === 'subscription_count';
        });
    }

    public function testSubscriptionCountNotFiredForPresenceChannels(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => [],
            'subscription_count' => true,
        ]));

        $this->subscribeConnection('presence-test', ['user_id' => '1', 'user_info' => ['name' => 'Test']]);

        Queue::assertNotPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            return $job->payload->events[0]['name'] === 'subscription_count';
        });
    }

    public function testSubscriptionCountNotFiredForPresenceCacheChannels(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => [],
            'subscription_count' => true,
        ]));

        $this->subscribeConnection('presence-cache-test', ['user_id' => '1', 'user_info' => ['name' => 'Test']]);

        Queue::assertNotPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            return $job->payload->events[0]['name'] === 'subscription_count';
        });
    }

    public function testSubscriptionCountFiredForPrivateChannels(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => [],
            'subscription_count' => true,
        ]));

        $this->subscribeConnection('private-test');

        Queue::assertPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            return $job->payload->events[0]['name'] === 'subscription_count';
        });
    }

    public function testSubscriptionCountFiredForCacheChannels(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => [],
            'subscription_count' => true,
        ]));

        $this->subscribeConnection('cache-test');

        Queue::assertPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            return $job->payload->events[0]['name'] === 'subscription_count';
        });
    }

    // ── Disconnect smoothing ──────────────────────────────────────────

    public function testDisconnectDefersChannelVacatedWebhook(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => ['channel_vacated'],
            'disconnect_smoothing_ms' => 3000,
        ]));

        $connection = $this->subscribeConnection('test-channel');
        Queue::fake();

        // Simulate disconnect (Server::close sets isDisconnecting)
        $server = $this->app->make(Server::class);
        $server->close($connection);

        // Webhook should not fire immediately — it's deferred
        Queue::assertNotPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            return $job->payload->events[0]['name'] === 'channel_vacated';
        });
    }

    public function testExplicitUnsubscribeFiresChannelVacatedImmediately(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => ['channel_vacated'],
            'disconnect_smoothing_ms' => 3000,
        ]));

        $connection = $this->subscribeConnection('test-channel');
        Queue::fake();

        // Explicit unsubscribe via EventHandler (isDisconnecting is false)
        $handler = new EventHandler($this->app->make(ChannelManager::class));
        $handler->unsubscribe($connection, 'test-channel');

        // Webhook should fire immediately — no deferral for explicit unsubscribe
        Queue::assertPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            return $job->payload->events[0]['name'] === 'channel_vacated';
        });
    }

    // ── Reconnect suppression ─────────────────────────────────────────

    public function testReconnectWithinSmoothingWindowSuppressesChannelOccupied(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => ['channel_occupied', 'channel_vacated'],
            'disconnect_smoothing_ms' => 3000,
        ]));

        // Subscribe, then disconnect (sets smoothing marker + defers vacated)
        $connection = $this->subscribeConnection('test-channel');
        $server = $this->app->make(Server::class);
        $server->close($connection);

        // Reset queue to isolate the reconnect
        Queue::fake();

        // Reconnect — should suppress channel_occupied
        $this->subscribeConnection('test-channel');

        Queue::assertNotPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            return $job->payload->events[0]['name'] === 'channel_occupied';
        });
    }

    public function testNormalSubscribeFiresChannelOccupied(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => ['channel_occupied'],
            'disconnect_smoothing_ms' => 3000,
        ]));

        // First subscribe — no prior disconnect, no smoothing marker
        $this->subscribeConnection('test-channel');

        Queue::assertPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            return $job->payload->events[0]['name'] === 'channel_occupied';
        });
    }

    public function testCrossWorkerSmoothingMarkerSuppressesChannelOccupied(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => ['channel_occupied'],
            'disconnect_smoothing_ms' => 3000,
        ]));

        // Simulate a marker set by another worker's disconnect
        // (no local timer — cancelChannelVacated will return false)
        $sharedState = $this->app->make(SharedState::class);
        $sharedState->setSmoothingPending('123456', 'test-channel', 3000);

        // Also need SharedState to reflect the channel going 0→1
        // (the other worker decremented to 0, now we increment to 1)
        $this->subscribeConnection('test-channel');

        // channel_occupied should be suppressed by the shared marker alone
        Queue::assertNotPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            return $job->payload->events[0]['name'] === 'channel_occupied';
        });
    }

    public function testConsumedMarkerDoesNotSuppressSubsequentLegitimateOccupied(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => ['channel_occupied', 'channel_vacated'],
            'disconnect_smoothing_ms' => 3000,
        ]));

        // Set marker (simulating another worker's disconnect)
        $sharedState = $this->app->make(SharedState::class);
        $sharedState->setSmoothingPending('123456', 'test-channel', 3000);

        // Subscribe — consumes the marker, suppresses channel_occupied
        $connection = $this->subscribeConnection('test-channel');

        // Explicit unsubscribe — fires channel_vacated immediately, no new marker
        $handler = new EventHandler($this->app->make(ChannelManager::class));
        $handler->unsubscribe($connection, 'test-channel');

        // Reset queue
        Queue::fake();

        // New subscribe — marker was consumed, should fire channel_occupied normally
        $this->subscribeConnection('test-channel');

        Queue::assertPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            return $job->payload->events[0]['name'] === 'channel_occupied';
        });
    }

    // ── Subscription count throttling ─────────────────────────────────

    public function testSubscriptionCountThrottledAbove100Subscribers(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => [],
            'subscription_count' => true,
        ]));

        // Mock SharedState to return count >100 and lock already held
        $sharedState = Double::for(SharedState::class)->strict();
        $sharedState->allows('subscribe')
            ->returns(new SubscriptionResult(
                channelOccupied: true,
                channelVacated: false,
                memberAdded: false,
                memberRemoved: false,
                subscriptionCount: 150,
            ));
        $sharedState->allows('trySubscriptionCountLock')
            ->with('123456', 'test-channel')
            ->returns(false);
        $sharedState->allows('clearSmoothingPending')->returns(false);
        $this->app->instance(SharedState::class, $sharedState);

        $channel = new Channel('test-channel');
        $channel->subscribe($this->connection);

        // subscription_count should be suppressed (lock held)
        Queue::assertNotPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            return $job->payload->events[0]['name'] === 'subscription_count';
        });
    }

    public function testSubscriptionCountFiresAbove100WhenLockAcquired(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => [],
            'subscription_count' => true,
        ]));

        // Mock SharedState to return count >100 and lock acquired
        $sharedState = Double::for(SharedState::class)->strict();
        $sharedState->allows('subscribe')
            ->returns(new SubscriptionResult(
                channelOccupied: true,
                channelVacated: false,
                memberAdded: false,
                memberRemoved: false,
                subscriptionCount: 150,
            ));
        $sharedState->allows('trySubscriptionCountLock')
            ->with('123456', 'test-channel')
            ->returns(true);
        $sharedState->allows('clearSmoothingPending')->returns(false);
        $this->app->instance(SharedState::class, $sharedState);

        $channel = new Channel('test-channel');
        $channel->subscribe($this->connection);

        // subscription_count should fire with count 150
        Queue::assertPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            $event = $job->payload->events[0];

            return $event['name'] === 'subscription_count'
                && $event['subscription_count'] === 150;
        });
    }
}
