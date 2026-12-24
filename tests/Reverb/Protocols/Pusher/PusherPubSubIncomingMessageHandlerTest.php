<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb\Protocols\Pusher;

use Hypervel\Reverb\Protocols\Pusher\MetricType;
use Hypervel\Reverb\Protocols\Pusher\PusherPubSubIncomingMessageHandler;
use Hypervel\Reverb\Servers\Hypervel\Contracts\PubSubProvider;
use Hypervel\Tests\Reverb\TestCase;
use JMac\Testing\Double;
use PHPUnit\Framework\Attributes\DataProvider;

use function json_encode;

class PusherPubSubIncomingMessageHandlerTest extends TestCase
{
    #[DataProvider('metricReplies')]
    public function testRespondsToMetricsRequests(MetricType $type, array $payload): void
    {
        $pubSub = Double::for(PubSubProvider::class)->strict();
        $pubSub->expects('publish')->with(['type' => 'test', 'payload' => $payload])->returns(1);
        $this->app->instance(PubSubProvider::class, $pubSub);

        (new PusherPubSubIncomingMessageHandler)->handle(json_encode([
            'type' => 'metrics_request',
            'app_id' => '123456',
            'request_id' => 'test',
            'metric_type' => $type->value,
            'options' => ['channel' => 'presence-test'],
        ]));
    }

    /**
     * Provide each metric type with its reply when no channels are occupied.
     */
    public static function metricReplies(): array
    {
        return [
            'connections' => [MetricType::Connections, ['count' => 0]],
            'channel' => [MetricType::Channel, []],
            'channels' => [MetricType::Channels, []],
            'presence' => [MetricType::Presence, ['exists' => false, 'presence' => false, 'users' => []]],
        ];
    }

    public function testDeliversAMetricReplyWithoutATopLevelApplicationToItsListener(): void
    {
        $handler = new PusherPubSubIncomingMessageHandler;
        $reply = ['type' => 'metric-key', 'payload' => ['occupied' => true]];
        $received = [];

        $handler->listen('metric-key', function (array $event) use (&$received): void {
            $received[] = $event;
        });

        $handler->handle(json_encode($reply));

        $this->assertSame([$reply], $received);
    }

    public function testUnknownEventTypeIsSilentlyIgnored(): void
    {
        $handler = new PusherPubSubIncomingMessageHandler;

        $connection = $this->subscribeConnection('test-channel');

        $handler->handle(json_encode([
            'type' => 'completely_unknown',
            'data' => [],
        ]));

        $connection->assertNothingReceived();
    }

    public function testMessageEventDispatchesToLocalConnections(): void
    {
        $connection = $this->subscribeConnection('test-channel');
        $handler = new PusherPubSubIncomingMessageHandler;
        $payload = ['channel' => 'test-channel', 'event' => 'TestEvent', 'data' => '{}'];

        $handler->handle(json_encode([
            'type' => 'message',
            'app_id' => '123456',
            'payload' => [...$payload, 'channel' => 'nonexistent-channel'],
        ]));

        $connection->assertNothingReceived();

        $handler->handle(json_encode([
            'type' => 'message',
            'app_id' => '123456',
            'payload' => $payload,
        ]));

        $connection->assertReceived($payload);
    }

    public function testMessageEventExcludesTheSocketOnTheWorkerThatOwnsIt(): void
    {
        $connection = $this->subscribeConnection('test-channel');
        $handler = new PusherPubSubIncomingMessageHandler;

        $handler->handle(json_encode([
            'type' => 'message',
            'app_id' => '123456',
            'socket_id' => $connection->id(),
            'payload' => [
                'channel' => 'test-channel',
                'event' => 'TestEvent',
                'data' => '{}',
            ],
        ]));

        $connection->assertNothingReceived();
    }
}
