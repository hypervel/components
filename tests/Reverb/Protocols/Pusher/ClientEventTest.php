<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb\Protocols\Pusher;

use Hypervel\Reverb\Protocols\Pusher\Channels\ChannelConnection;
use Hypervel\Reverb\Protocols\Pusher\ClientEvent;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelConnectionManager;
use Hypervel\Reverb\Webhooks\Jobs\WebhookDeliveryJob;
use Hypervel\Support\Arr;
use Hypervel\Support\Facades\Queue;
use Hypervel\Tests\Reverb\Fixtures\FakeConnection;
use Hypervel\Tests\Reverb\ReverbTestCase;
use JMac\Testing\Double;

use function array_replace;
use function json_encode;

class ClientEventTest extends ReverbTestCase
{
    protected ChannelConnectionManager $channelConnectionManager;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->channelConnectionManager = Double::for(ChannelConnectionManager::class)->strict();
        $this->channelConnectionManager->allows('for')
            ->returns($this->channelConnectionManager);
        $this->app->bind(ChannelConnectionManager::class, fn () => $this->channelConnectionManager);
    }

    public function testCanForwardAClientMessage(): void
    {
        $this->channels()->findOrCreate('private-test-channel');

        $connectionOne = collect(static::factory(data: ['user_info' => ['name' => 'Joe'], 'user_id' => '1']))->first();
        $connectionTwo = collect(static::factory(data: ['user_info' => ['name' => 'Joe'], 'user_id' => '2']))->first();

        $this->channelConnectionManager->allows('find')
            ->returns($connectionOne);
        $this->channelConnectionManager->allows('all')
            ->returns([$connectionOne, $connectionTwo]);

        ClientEvent::handle(
            $connectionOne->connection(),
            [
                'event' => 'client-test-message',
                'channel' => 'private-test-channel',
                'data' => ['foo' => 'bar'],
            ]
        );

        $connectionOne->connection()->assertNothingReceived();
        $connectionTwo->connection()->assertReceived([
            'event' => 'client-test-message',
            'channel' => 'private-test-channel',
            'data' => ['foo' => 'bar'],
            'user_id' => '1',
        ]);
    }

    public function testClientMessagePreservesZeroUserIdInBroadcastAndWebhook(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => ['client_event'],
        ]));

        $this->channels()->findOrCreate('presence-test-channel');

        $connectionOne = collect(static::factory(data: ['user_info' => ['name' => 'Zero'], 'user_id' => 0]))->first();
        $connectionTwo = collect(static::factory(data: ['user_info' => ['name' => 'Two'], 'user_id' => '2']))->first();

        $this->channelConnectionManager->allows('find')
            ->returns($connectionOne);
        $this->channelConnectionManager->allows('all')
            ->returns([$connectionOne, $connectionTwo]);

        ClientEvent::handle(
            $connectionOne->connection(),
            [
                'event' => 'client-test-message',
                'channel' => 'presence-test-channel',
                'data' => ['foo' => 'bar'],
            ]
        );

        $connectionTwo->connection()->assertReceived([
            'event' => 'client-test-message',
            'channel' => 'presence-test-channel',
            'data' => ['foo' => 'bar'],
            'user_id' => '0',
        ]);

        Queue::assertPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            $event = $job->payload->events[0];

            return $event['name'] === 'client_event'
                && $event['user_id'] === '0'
                && $event['channel'] === 'presence-test-channel';
        });
    }

    // REMOVED: Laravel's "can forward an unauthenticated client message on public channel" test. In members mode,
    // anyone can subscribe to a public channel, so membership there doesn't authorize publishing client events.
    public function testRejectClientEventOnPublicChannelInMembersMode(): void
    {
        $this->channels()->findOrCreate('test-channel');

        $connections = static::factory(3);

        $connection = $connections[0]->connection();

        ClientEvent::handle(
            $connection,
            [
                'event' => 'client-test-message',
                'channel' => 'test-channel',
                'data' => ['foo' => 'bar'],
            ]
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4301,
                'message' => 'Client events are only supported on private and presence channels.',
            ]),
        ]);

        // Other connections should not receive the event
        $connections[1]->connection()->assertNothingReceived();
        $connections[2]->connection()->assertNothingReceived();
    }

    public function testAllowsClientEventOnPublicChannelInAllMode(): void
    {
        config()->set('reverb.apps.apps.0.accept_client_events_from', 'all');
        $this->channels()->findOrCreate('test-channel');

        $this->channelConnectionManager->expects('all')
            ->returns($connections = static::factory(3));

        ClientEvent::handle(
            $connections[0]->connection(),
            [
                'event' => 'client-test-message',
                'channel' => 'test-channel',
                'data' => ['foo' => 'bar'],
            ]
        );

        $connections[0]->connection()->assertNothingReceived();
        $connections[1]->connection()->assertReceived([
            'event' => 'client-test-message',
            'channel' => 'test-channel',
            'data' => ['foo' => 'bar'],
        ]);
    }

    public function testRejectClientEventOnPublicChannelDoesNotProduceWebhook(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => ['client_event'],
        ]));

        $this->channels()->findOrCreate('test-channel');

        $connection = new FakeConnection;

        ClientEvent::handle(
            $connection,
            [
                'event' => 'client-test-message',
                'channel' => 'test-channel',
                'data' => ['foo' => 'bar'],
            ]
        );

        Queue::assertNotPushed(WebhookDeliveryJob::class);
    }

    public function testDoesNotForwardUnauthenticatedClientMessageWhenInMembersMode(): void
    {
        $this->channels()->findOrCreate('private-test-channel');

        $connectionOne = collect(static::factory(data: ['user_info' => ['name' => 'Joe'], 'user_id' => '1']))->first();
        $connectionTwo = collect(static::factory(data: ['user_info' => ['name' => 'Joe'], 'user_id' => '2']))->first();

        $this->channelConnectionManager->allows('find')
            ->returns(null);
        $this->channelConnectionManager->allows('all')
            ->returns([$connectionTwo]);

        ClientEvent::handle(
            $connectionOne->connection(),
            [
                'event' => 'client-test-message',
                'channel' => 'private-test-channel',
                'data' => ['foo' => 'bar'],
            ]
        );

        $connectionOne->connection()->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4009,
                'message' => 'The client is not a member of the specified channel.',
            ]),
        ]);
        $connectionTwo->connection()->assertNothingReceived();
    }

    public function testRequiresChannelMembershipWhenAcceptClientEventsFromIsNotConfigured(): void
    {
        config()->set(
            'reverb.apps.apps.0',
            Arr::except(config()->array('reverb.apps.apps.0'), 'accept_client_events_from'),
        );
        $this->channels()->findOrCreate('private-test-channel');

        $connection = new FakeConnection;

        $this->channelConnectionManager->expects('find')->returns(null);
        $this->channelConnectionManager->expects('all')->never();

        ClientEvent::handle(
            $connection,
            [
                'event' => 'client-test-message',
                'channel' => 'private-test-channel',
                'data' => ['foo' => 'bar'],
            ]
        );

        $connection->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4009,
                'message' => 'The client is not a member of the specified channel.',
            ]),
        ]);
    }

    public function testDoesNotForwardClientMessageWhenSetToNone(): void
    {
        config()->set('reverb.apps.apps.0.accept_client_events_from', 'none');
        $this->channels()->findOrCreate('private-test-channel');

        $connectionOne = collect(static::factory(data: ['user_info' => ['name' => 'Joe'], 'user_id' => '1']))->first();
        $connectionTwo = collect(static::factory(data: ['user_info' => ['name' => 'Joe'], 'user_id' => '2']))->first();

        $this->channelConnectionManager->allows('find')
            ->returns($connectionOne);
        $this->channelConnectionManager->allows('all')
            ->returns([$connectionOne, $connectionTwo]);

        ClientEvent::handle(
            $connectionOne->connection(),
            [
                'event' => 'client-test-message',
                'channel' => 'private-test-channel',
                'data' => ['foo' => 'bar'],
            ]
        );

        $connectionOne->connection()->assertReceived([
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => 4301,
                'message' => 'The app does not have client messaging enabled.',
            ]),
        ]);
        $connectionTwo->connection()->assertNothingReceived();
    }

    public function testForwardsAClientMessageForUnauthenticatedClientWhenSetToAll(): void
    {
        config()->set('reverb.apps.apps.0.accept_client_events_from', 'all');
        $connection = new FakeConnection;
        $this->channels()->findOrCreate('test-channel');

        $this->channelConnectionManager->expects('all')
            ->returns($connections = static::factory());

        ClientEvent::handle(
            $connection,
            [
                'event' => 'client-test-message',
                'channel' => 'test-channel',
                'data' => ['foo' => 'bar'],
            ]
        );

        collect($connections)->first()->assertReceived([
            'event' => 'client-test-message',
            'channel' => 'test-channel',
            'data' => ['foo' => 'bar'],
        ]);
    }

    public function testDoesNotForwardAMessageToItself(): void
    {
        $connection = new ChannelConnection(new FakeConnection);
        $this->channels()->findOrCreate('private-test-channel');

        $this->channelConnectionManager->expects('all')
            ->returns([$connection]);
        $this->channelConnectionManager->allows('find')
            ->returns($connection);

        ClientEvent::handle(
            $connection->connection(),
            [
                'event' => 'client-test-message',
                'channel' => 'private-test-channel',
                'data' => ['foo' => 'bar'],
            ]
        );

        $connection->connection()->assertNothingReceived();
    }

    public function testWebhookIncludesUserIdForPresenceChannelInAllMode(): void
    {
        Queue::fake();

        config()->set('reverb.apps.apps.0.accept_client_events_from', 'all');
        config()->set('reverb.apps.apps.0.webhooks', array_replace($this->webhookConfig(), [
            'url' => 'https://example.com/webhook',
            'events' => ['client_event'],
        ]));

        $connectionData = ['user_info' => ['name' => 'Taylor'], 'user_id' => '42'];
        $channelConnection = collect(static::factory(data: $connectionData))->first();

        $this->channels()->findOrCreate('presence-test-channel');

        $this->channelConnectionManager->allows('find')
            ->returns($channelConnection);
        $this->channelConnectionManager->allows('all')
            ->returns([$channelConnection]);

        ClientEvent::handle(
            $channelConnection->connection(),
            [
                'event' => 'client-test-message',
                'channel' => 'presence-test-channel',
                'data' => ['foo' => 'bar'],
            ]
        );

        Queue::assertPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            $event = $job->payload->events[0];

            return $event['name'] === 'client_event'
                && $event['user_id'] === '42'
                && $event['channel'] === 'presence-test-channel';
        });
    }

    public function testFailsOnUnsupportedMessage(): void
    {
        $this->channels()->findOrCreate('test-channel');

        $connection = new FakeConnection;

        $this->channelConnectionManager->expects('all')->never();

        ClientEvent::handle(
            $connection,
            [
                'event' => 'test-message',
                'channel' => 'test-channel',
                'data' => ['foo' => 'bar'],
            ]
        );
    }
}
