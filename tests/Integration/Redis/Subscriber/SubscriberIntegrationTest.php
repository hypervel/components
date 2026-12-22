<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Redis\Subscriber;

use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Redis\Subscriber\Subscriber;
use Hypervel\Testbench\TestCase;
use Redis;

use function Hypervel\Coroutine\go;
use function is_string;
use function str_replace;
use function uniqid;
use function usleep;

/**
 * Integration tests for the coroutine-native Redis Subscriber.
 *
 * These tests connect to a real Redis server and verify full pub/sub
 * round-trips using the socket-based subscriber (not phpredis).
 */
class SubscriberIntegrationTest extends TestCase
{
    use InteractsWithRedis;

    public function testSubscribeReceivesMessage(): void
    {
        $channelName = 'test_sub_' . uniqid();
        $subscriber = $this->createTestSubscriber();

        try {
            $subscriber->subscribe($channelName);

            go(function () use ($channelName) {
                usleep(50_000);
                $this->publishViaRawClient($channelName, 'hello');
            });

            $message = $subscriber->channel()->pop(5.0);

            $this->assertNotFalse($message, 'Timed out waiting for message');
            $this->assertSame($channelName, $message->channel);
            $this->assertSame('hello', $message->payload);
            $this->assertNull($message->pattern);
        } finally {
            $subscriber->close();
        }
    }

    public function testSubscribePreservesBinaryPayloadBytes(): void
    {
        $channelName = 'test_binary_' . uniqid();
        $payload = "before\r\nafter\0tail";
        $subscriber = $this->createTestSubscriber();

        try {
            $subscriber->subscribe($channelName);

            go(function () use ($channelName, $payload): void {
                usleep(50_000);
                $this->publishViaRawClient($channelName, $payload);
            });

            $message = $subscriber->channel()->pop(5.0);

            $this->assertNotFalse($message, 'Timed out waiting for binary message');
            $this->assertSame($payload, $message->payload);
        } finally {
            $subscriber->close();
        }
    }

    public function testSubscribeToMultipleChannels(): void
    {
        $channel1 = 'test_multi_a_' . uniqid();
        $channel2 = 'test_multi_b_' . uniqid();
        $subscriber = $this->createTestSubscriber();

        try {
            $subscriber->subscribe($channel1, $channel2);

            go(function () use ($channel1, $channel2) {
                usleep(50_000);
                $this->publishViaRawClient($channel1, 'msg1');
                $this->publishViaRawClient($channel2, 'msg2');
            });

            $message1 = $subscriber->channel()->pop(5.0);
            $this->assertNotFalse($message1, 'Timed out waiting for message 1');

            $message2 = $subscriber->channel()->pop(5.0);
            $this->assertNotFalse($message2, 'Timed out waiting for message 2');

            $channels = [$message1->channel, $message2->channel];
            $payloads = [$message1->payload, $message2->payload];

            $this->assertContains($channel1, $channels);
            $this->assertContains($channel2, $channels);
            $this->assertContains('msg1', $payloads);
            $this->assertContains('msg2', $payloads);
        } finally {
            $subscriber->close();
        }
    }

    public function testUnsubscribeStopsReceivingFromChannel(): void
    {
        $channel1 = 'test_unsub_keep_' . uniqid();
        $channel2 = 'test_unsub_drop_' . uniqid();
        $subscriber = $this->createTestSubscriber();

        try {
            $subscriber->subscribe($channel1, $channel2);
            $subscriber->unsubscribe($channel2);

            go(function () use ($channel1, $channel2) {
                usleep(50_000);
                // Publish to unsubscribed channel first — should be ignored
                $this->publishViaRawClient($channel2, 'dropped');
                // Then publish to subscribed channel
                $this->publishViaRawClient($channel1, 'kept');
            });

            $message = $subscriber->channel()->pop(5.0);
            $this->assertNotFalse($message, 'Timed out waiting for message');
            $this->assertSame($channel1, $message->channel);
            $this->assertSame('kept', $message->payload);
        } finally {
            $subscriber->close();
        }
    }

    public function testPsubscribeReceivesMatchingMessage(): void
    {
        $pattern = 'test_psub_' . uniqid() . ':*';
        $publishChannel = str_replace('*', 'specific', $pattern);
        $subscriber = $this->createTestSubscriber();

        try {
            $subscriber->psubscribe($pattern);

            go(function () use ($publishChannel) {
                usleep(50_000);
                $this->publishViaRawClient($publishChannel, 'pattern_data');
            });

            $message = $subscriber->channel()->pop(5.0);

            $this->assertNotFalse($message, 'Timed out waiting for pmessage');
            $this->assertSame($publishChannel, $message->channel);
            $this->assertSame('pattern_data', $message->payload);
            $this->assertSame($pattern, $message->pattern);
        } finally {
            $subscriber->close();
        }
    }

    public function testPatternSubscriptionsTreatTheConnectionPrefixLiterally(): void
    {
        $prefix = 'app[1]:';
        $pattern1 = 'test_punsub_keep_' . uniqid() . ':*';
        $pattern2 = 'test_punsub_drop_' . uniqid() . ':*';
        $channel1 = str_replace('*', 'event', $pattern1);
        $channel2 = str_replace('*', 'event', $pattern2);
        $subscriber = $this->createTestSubscriber($prefix);

        try {
            $subscriber->psubscribe($pattern1, $pattern2);
            $subscriber->punsubscribe($pattern2);

            $this->publishViaRawClient('app1:' . $channel1, 'other application');
            $this->publishViaRawClient($prefix . $channel2, 'dropped');
            $this->publishViaRawClient($prefix . $channel1, 'kept');

            $message = $subscriber->channel()->pop(5.0);
            $this->assertNotFalse($message, 'Timed out waiting for pmessage');
            $this->assertSame($prefix . $channel1, $message->channel);
            $this->assertSame('kept', $message->payload);
            $this->assertSame('app\[1]:' . $pattern1, $message->pattern);
        } finally {
            $subscriber->close();
        }
    }

    public function testSubscribeWithPrefixPrependsToChannels(): void
    {
        $rawChannel = 'test_prefix_' . uniqid();
        $prefix = 'myapp:';
        $subscriber = $this->createTestSubscriber(prefix: $prefix);

        try {
            $subscriber->subscribe($rawChannel);

            go(function () use ($rawChannel, $prefix) {
                usleep(50_000);
                // Publish to the full prefixed channel name
                $this->publishViaRawClient($prefix . $rawChannel, 'prefixed');
            });

            $message = $subscriber->channel()->pop(5.0);

            $this->assertNotFalse($message, 'Timed out waiting for prefixed message');
            $this->assertSame($prefix . $rawChannel, $message->channel);
            $this->assertSame('prefixed', $message->payload);
        } finally {
            $subscriber->close();
        }
    }

    public function testPingReturnsPongWhileSubscribed(): void
    {
        $channelName = 'test_ping_' . uniqid();
        $subscriber = $this->createTestSubscriber();

        try {
            $subscriber->subscribe($channelName);

            $this->assertSame('pong', $subscriber->ping(5.0));
        } finally {
            $subscriber->close();
        }
    }

    public function testPingReturnsPongBeforeSubscribing(): void
    {
        $subscriber = $this->createTestSubscriber();

        try {
            $this->assertSame('pong', $subscriber->ping(5.0));
        } finally {
            $subscriber->close();
        }
    }

    public function testUnsubscribeAllSettlesEveryTrackedCategory(): void
    {
        $channel1 = 'test_unsub_all_a_' . uniqid();
        $channel2 = 'test_unsub_all_b_' . uniqid();
        $pattern1 = 'test_punsub_all_a_' . uniqid() . ':*';
        $pattern2 = 'test_punsub_all_b_' . uniqid() . ':*';
        $subscriber = $this->createTestSubscriber();

        try {
            $subscriber->subscribe($channel1, $channel2);
            $subscriber->psubscribe($pattern1, $pattern2);
            $subscriber->unsubscribe();
            $subscriber->punsubscribe();

            $subscriber->subscribe($channel1);
            $subscriber->unsubscribe();

            $this->assertSame('pong', $subscriber->ping(5.0));
        } finally {
            $subscriber->close();
        }
    }

    public function testCloseStopsReceivingMessages(): void
    {
        $channelName = 'test_close_' . uniqid();
        $subscriber = $this->createTestSubscriber();

        try {
            $subscriber->subscribe($channelName);

            $this->assertFalse($subscriber->closed);

            $subscriber->close();

            $this->assertTrue($subscriber->closed);
            $this->assertFalse($subscriber->channel()->pop(0.1));
        } finally {
            $subscriber->close();
        }
    }

    /**
     * Create a Subscriber connected to the test Redis server.
     */
    private function createTestSubscriber(string $prefix = ''): Subscriber
    {
        $password = env('REDIS_PASSWORD');

        return new Subscriber(
            host: env('REDIS_HOST', '127.0.0.1'),
            port: (int) env('REDIS_PORT', 6379),
            password: is_string($password) && $password !== '' ? $password : null,
            timeout: 5.0,
            prefix: $prefix,
        );
    }

    /**
     * Publish a message using a raw phpredis client (separate connection).
     */
    private function publishViaRawClient(string $channel, string $message): void
    {
        $client = new Redis;
        $client->connect(
            env('REDIS_HOST', '127.0.0.1'),
            (int) env('REDIS_PORT', 6379)
        );

        try {
            $auth = env('REDIS_PASSWORD');

            if (is_string($auth) && $auth !== '') {
                $client->auth($auth);
            }

            $client->publish($channel, $message);
        } finally {
            $client->close();
        }
    }
}
