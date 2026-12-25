<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Reverb;

use Hypervel\Support\Facades\Broadcast;
use Hypervel\Testbench\Foundation\Application as TestbenchApplication;
use PHPUnit\Framework\Attributes\DataProvider;
use Swoole\Coroutine\Http\Client;
use Swoole\WebSocket\CloseFrame;

use function array_column;
use function json_decode;
use function json_encode;
use function rawurlencode;
use function sprintf;
use function str_repeat;
use function strlen;
use function usleep;

/**
 * End-to-end integration tests for the Reverb WebSocket server.
 *
 * Requires a running test server: php tests/Integration/Reverb/Fixtures/server.php
 */
class ServerTest extends ReverbIntegrationTestCase
{
    // ── Connection lifecycle ────────────────────────────────────────────

    public function testCanConnectAndReceiveConnectionEstablished(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $this->assertNotEmpty($socketId);
        $this->assertMatchesRegularExpression('/^\d+\.\d+$/', $socketId);

        $this->disconnect($client);
    }

    public function testFailsToConnectWithInvalidAppKey(): void
    {
        $client = new \Swoole\Coroutine\Http\Client($this->getServerHost(), $this->getServerPort());
        $client->upgrade('/app/invalid-key');

        $frame = $client->recv(3);

        $this->assertNotFalse($frame);
        $data = json_decode($frame->data, associative: true);
        $this->assertSame('pusher:error', $data['event']);

        $errorData = json_decode($data['data'], associative: true);
        $this->assertSame(4001, $errorData['code']);
        $this->assertSame('Application does not exist', $errorData['message']);

        $client->close();
    }

    public function testRejectsAHandshakeWithAnInvalidWebsocketKey(): void
    {
        $client = new Client($this->getServerHost(), $this->getServerPort());
        $client->set(['timeout' => 5]);
        $client->setHeaders([
            'Connection' => 'Upgrade',
            'Upgrade' => 'websocket',
            'Sec-WebSocket-Key' => 'invalid-key',
            'Sec-WebSocket-Version' => '13',
        ]);
        $client->get('/app/' . $this->appKey);

        $this->assertSame(400, $client->getStatusCode());

        $client->close();
    }

    public function testRejectsAHandshakeRequestingAnUnsupportedWebsocketVersion(): void
    {
        $client = new Client($this->getServerHost(), $this->getServerPort());
        $client->set(['timeout' => 5]);
        $client->setHeaders([
            'Connection' => 'Upgrade',
            'Upgrade' => 'websocket',
            'Sec-WebSocket-Key' => 'dGhlIHNhbXBsZSBub25jZQ==',
            'Sec-WebSocket-Version' => '8',
        ]);
        $client->get('/app/' . $this->appKey);

        $this->assertSame(426, $client->getStatusCode());
        $this->assertSame('13', $client->getHeaders()['sec-websocket-version'] ?? null);

        $client->close();
    }

    // ── Channel subscriptions ──────────────────────────────────────────

    public function testCanSubscribeToAPublicChannel(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $response = $this->subscribe($client, $socketId, 'test-channel');

        $data = json_decode($response, associative: true);
        $this->assertSame('pusher_internal:subscription_succeeded', $data['event']);
        $this->assertSame('test-channel', $data['channel']);

        // Verify via HTTP API that the channel is occupied
        $result = $this->signedServerRequest('channels/test-channel?info=subscription_count');
        $body = json_decode($result['body'], associative: true);
        $this->assertTrue($body['occupied']);
        $this->assertSame(1, $body['subscription_count']);

        $this->disconnect($client);
    }

    public function testCanSubscribeToAPrivateChannel(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $response = $this->subscribe($client, $socketId, 'private-test-channel');

        $data = json_decode($response, associative: true);
        $this->assertSame('pusher_internal:subscription_succeeded', $data['event']);
        $this->assertSame('private-test-channel', $data['channel']);

        $this->disconnect($client);
    }

    public function testCanSubscribeToAPresenceChannel(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $response = $this->subscribe($client, $socketId, 'presence-test-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'Test User'],
        ]);

        $data = json_decode($response, associative: true);
        $this->assertSame('pusher_internal:subscription_succeeded', $data['event']);
        $this->assertStringContainsString('Test User', $data['data']);

        $this->disconnect($client);
    }

    public function testCanSubscribeToACacheChannel(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $response = $this->subscribe($client, $socketId, 'cache-test-channel');

        $data = json_decode($response, associative: true);
        $this->assertSame('pusher_internal:subscription_succeeded', $data['event']);

        // Should also receive cache_miss since no cached payload
        $miss = $this->recv($client, 0.1);
        if ($miss !== null) {
            $missData = json_decode($miss, associative: true);
            $this->assertSame('pusher:cache_miss', $missData['event']);
        }

        $this->disconnect($client);
    }

    public function testCanSubscribeToAPrivateCacheChannel(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $response = $this->subscribe($client, $socketId, 'private-cache-test-channel');

        $data = json_decode($response, associative: true);
        $this->assertSame('pusher_internal:subscription_succeeded', $data['event']);

        $this->disconnect($client);
    }

    public function testCanSubscribeToAPresenceCacheChannel(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $response = $this->subscribe($client, $socketId, 'presence-cache-test-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'Test User'],
        ]);

        $data = json_decode($response, associative: true);
        $this->assertSame('pusher_internal:subscription_succeeded', $data['event']);

        $this->disconnect($client);
    }

    public function testFailsToSubscribeToPrivateChannelWithInvalidAuth(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $client->push(json_encode([
            'event' => 'pusher:subscribe',
            'data' => [
                'channel' => 'private-test-channel',
                'auth' => 'invalid-signature',
            ],
        ]));

        $response = $this->recv($client);
        $data = json_decode($response, associative: true);
        $this->assertSame('pusher:error', $data['event']);
        $this->assertStringContainsString('4009', $data['data']);

        $result = $this->signedServerRequest('channels/private-test-channel?info=subscription_count');
        $this->assertSame(200, $result['status']);
        $body = json_decode($result['body'], associative: true);
        $this->assertFalse($body['occupied']);

        $this->disconnect($client);
    }

    public function testFailsToSubscribeToPresenceChannelWithInvalidAuth(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $client->push(json_encode([
            'event' => 'pusher:subscribe',
            'data' => [
                'channel' => 'presence-test-channel',
                'auth' => 'invalid-signature',
            ],
        ]));

        $response = $this->recv($client);
        $data = json_decode($response, associative: true);
        $this->assertSame('pusher:error', $data['event']);
        $this->assertStringContainsString('4009', $data['data']);

        $this->disconnect($client);
    }

    public function testFailsToSubscribeToPrivateChannelWithNullAuth(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $client->push(json_encode([
            'event' => 'pusher:subscribe',
            'data' => [
                'channel' => 'private-test-channel',
                'auth' => null,
            ],
        ]));

        $response = $this->recv($client);
        $data = json_decode($response, associative: true);
        $this->assertSame('pusher:error', $data['event']);
        $this->assertStringContainsString('4009', $data['data']);

        $this->disconnect($client);
    }

    public function testFailsToSubscribeToPrivateCacheChannelWithInvalidAuth(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $client->push(json_encode([
            'event' => 'pusher:subscribe',
            'data' => [
                'channel' => 'private-cache-test-channel',
                'auth' => 'invalid-signature',
            ],
        ]));

        $response = $this->recv($client);
        $data = json_decode($response, associative: true);
        $this->assertSame('pusher:error', $data['event']);
        $this->assertStringContainsString('4009', $data['data']);

        $this->disconnect($client);
    }

    public function testFailsToSubscribeToPresenceCacheChannelWithInvalidAuth(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $client->push(json_encode([
            'event' => 'pusher:subscribe',
            'data' => [
                'channel' => 'presence-cache-test-channel',
                'auth' => 'invalid-signature',
            ],
        ]));

        $response = $this->recv($client);
        $data = json_decode($response, associative: true);
        $this->assertSame('pusher:error', $data['event']);
        $this->assertStringContainsString('4009', $data['data']);

        $this->disconnect($client);
    }

    public function testFailsToSubscribeToPresenceChannelWithNullAuth(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $client->push(json_encode([
            'event' => 'pusher:subscribe',
            'data' => [
                'channel' => 'presence-test-channel',
                'auth' => null,
            ],
        ]));

        $response = $this->recv($client);
        $data = json_decode($response, associative: true);
        $this->assertSame('pusher:error', $data['event']);
        $this->assertStringContainsString('4009', $data['data']);

        $this->disconnect($client);
    }

    public function testLimitsTheNumberOfChannelsAConnectionCanSubscribeTo(): void
    {
        // App 2 (654321) has max_channels_per_connection=3
        ['client' => $client, 'socketId' => $socketId] = $this->connect('reverb-key-2');

        try {
            for ($i = 0; $i < 3; ++$i) {
                $response = $this->subscribe($client, $socketId, "test-channel-{$i}");
                $this->assertStringContainsString('subscription_succeeded', $response);
            }

            $response = $this->subscribe($client, $socketId, 'test-channel-3');
            $this->assertSame(
                '{"event":"pusher:subscription_error","data":"{\"type\":\"LimitReached\",\"error\":\"Connection is over channel quota\",\"status\":4300}","channel":"test-channel-3"}',
                $response,
            );

            $result = $this->signedServerRequest('channels/test-channel-3?info=subscription_count', '654321', 'reverb-key-2', 'reverb-secret-2');
            $this->assertSame(200, $result['status']);
            $body = json_decode($result['body'], associative: true);
            $this->assertFalse($body['occupied']);

            $response = $this->subscribe($client, $socketId, 'test-channel-0');
            $this->assertStringContainsString('subscription_succeeded', $response);

            $client->push(json_encode([
                'event' => 'pusher:unsubscribe',
                'data' => ['channel' => 'test-channel-0'],
            ]));

            $response = $this->subscribe($client, $socketId, 'test-channel-3');
            $this->assertStringContainsString('subscription_succeeded', $response);
        } finally {
            $this->disconnect($client);
            usleep(100_000);
        }
    }

    public function testLimitsTheLengthOfChannelNames(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        try {
            $validName = str_repeat('a', 164);
            $this->assertStringContainsString('subscription_succeeded', $this->subscribe($client, $socketId, $validName));

            $tooLongName = str_repeat('b', 165);
            $this->assertSame(
                '{"event":"pusher:subscription_error","data":"{\"type\":\"InvalidChannelName\",\"error\":\"Channel name is too long\",\"status\":4300}","channel":"' . $tooLongName . '"}',
                $this->subscribe($client, $socketId, $tooLongName),
            );

            $result = $this->signedServerRequest("channels/{$tooLongName}?info=subscription_count");
            $this->assertSame(200, $result['status']);
            $body = json_decode($result['body'], associative: true);
            $this->assertFalse($body['occupied']);
        } finally {
            $this->disconnect($client);
        }
    }

    // ── Broadcasting ───────────────────────────────────────────────────

    public function testCanReceiveAMessageBroadcastFromTheServer(): void
    {
        $app = TestbenchApplication::create();
        $clients = [];

        try {
            config(['broadcasting.connections.reverb' => [
                'driver' => 'reverb',
                'app_id' => $this->appId,
                'key' => $this->appKey,
                'secret' => $this->appSecret,
                'options' => ['host' => $this->getServerHost(), 'port' => $this->getServerPort(), 'scheme' => 'http'],
            ]]);

            for ($i = 0; $i < 3; ++$i) {
                ['client' => $client, 'socketId' => $socketId] = $this->connect();
                $clients[] = $client;
                $this->subscribe($client, $socketId, 'test-channel');
            }

            Broadcast::on('test-channel')->via('reverb')->as('OrderShipped')->with(['order_id' => 42])->sendNow();

            foreach ($clients as $client) {
                $frame = $this->recv($client);
                $this->assertNotNull($frame);
                $this->assertSame([
                    'event' => 'OrderShipped',
                    'data' => '{"order_id":42}',
                    'channel' => 'test-channel',
                ], $this->decodeEventMessage($frame));
            }
        } finally {
            foreach ($clients as $client) {
                $this->disconnect($client);
            }
            $app->terminate();
            $app->flush();
        }
    }

    public function testCanHandleAnEventOnPresenceChannel(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'presence-event-test-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'Test User'],
        ]);

        $this->triggerEvent(
            'presence-event-test-channel',
            'App\Events\TestEvent',
            ['foo' => 'bar'],
        );

        $msg = $this->recv($client);
        $this->assertNotNull($msg);

        $data = json_decode($msg, associative: true);
        $this->assertSame('App\Events\TestEvent', $data['event']);
        $this->assertSame('presence-event-test-channel', $data['channel']);

        $this->disconnect($client);
    }

    public function testCanReceiveACachedMessageWhenJoiningCacheChannel(): void
    {
        // First subscriber + trigger to create cached payload
        ['client' => $firstClient, 'socketId' => $firstSocketId] = $this->connect();
        $this->subscribe($firstClient, $firstSocketId, 'cache-test-channel-cached');

        $this->triggerEvent('cache-test-channel-cached', 'App\Events\TestEvent', ['foo' => 'bar']);

        // Drain the broadcast the first client receives
        $this->recv($firstClient, 0.1);

        // Second subscriber should get the cached payload
        ['client' => $secondClient, 'socketId' => $secondSocketId] = $this->connect();
        $this->subscribe($secondClient, $secondSocketId, 'cache-test-channel-cached');

        // After subscription_succeeded, should receive the cached event
        $cached = $this->recv($secondClient, 2);
        $this->assertNotNull($cached, 'Expected cached message');

        $data = json_decode($cached, associative: true);
        $this->assertSame('App\Events\TestEvent', $data['event']);

        $this->disconnect($firstClient);
        $this->disconnect($secondClient);
    }

    public function testCanReceiveACachedMessageWhenJoiningPrivateCacheChannel(): void
    {
        ['client' => $firstClient, 'socketId' => $firstSocketId] = $this->connect();
        $this->subscribe($firstClient, $firstSocketId, 'private-cache-test-channel-cached');

        $this->triggerEvent('private-cache-test-channel-cached', 'App\Events\TestEvent', ['foo' => 'bar']);
        $this->recv($firstClient, 0.1);

        ['client' => $secondClient, 'socketId' => $secondSocketId] = $this->connect();
        $this->subscribe($secondClient, $secondSocketId, 'private-cache-test-channel-cached');

        $cached = $this->recv($secondClient, 2);
        $this->assertNotNull($cached, 'Expected cached message on private-cache channel');
        $data = json_decode($cached, associative: true);
        $this->assertSame('App\Events\TestEvent', $data['event']);

        $this->disconnect($firstClient);
        $this->disconnect($secondClient);
    }

    public function testCanReceiveACachedMessageWhenJoiningPresenceCacheChannel(): void
    {
        ['client' => $firstClient, 'socketId' => $firstSocketId] = $this->connect();
        $this->subscribe($firstClient, $firstSocketId, 'presence-cache-test-channel-cached', [
            'user_id' => 1,
            'user_info' => ['name' => 'User 1'],
        ]);

        $this->triggerEvent('presence-cache-test-channel-cached', 'App\Events\TestEvent', ['foo' => 'bar']);
        $this->recv($firstClient, 0.1);

        ['client' => $secondClient, 'socketId' => $secondSocketId] = $this->connect();
        $this->subscribe($secondClient, $secondSocketId, 'presence-cache-test-channel-cached', [
            'user_id' => 2,
            'user_info' => ['name' => 'User 2'],
        ]);

        // After subscription_succeeded, the next frame is the cached payload.
        // (member_added goes to OTHER subscribers, not the joining client.)
        $cached = $this->recv($secondClient, 2);
        $this->assertNotNull($cached, 'Expected cached message on presence-cache channel');
        $data = json_decode($cached, associative: true);
        $this->assertSame('App\Events\TestEvent', $data['event']);

        $this->disconnect($firstClient);
        $this->disconnect($secondClient);
    }

    public function testReceivesCacheMissWhenNoCachedPayload(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'cache-empty-channel');

        $miss = $this->recv($client, 0.1);
        $this->assertNotNull($miss);

        $data = json_decode($miss, associative: true);
        $this->assertSame('pusher:cache_miss', $data['event']);
        $this->assertSame('cache-empty-channel', $data['channel']);

        $this->disconnect($client);
    }

    public function testReceivesCacheMissOnPrivateCacheChannelWithEmptyCache(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'private-cache-empty-channel');

        $miss = $this->recv($client, 0.1);
        $this->assertNotNull($miss);

        $data = json_decode($miss, associative: true);
        $this->assertSame('pusher:cache_miss', $data['event']);
        $this->assertSame('private-cache-empty-channel', $data['channel']);

        $this->disconnect($client);
    }

    public function testReceivesCacheMissOnPresenceCacheChannelWithEmptyCache(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'presence-cache-empty-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'User'],
        ]);

        $miss = $this->recv($client, 0.1);
        $this->assertNotNull($miss);

        $data = json_decode($miss, associative: true);
        $this->assertSame('pusher:cache_miss', $data['event']);
        $this->assertSame('presence-cache-empty-channel', $data['channel']);

        $this->disconnect($client);
    }

    // ── Presence channel notifications ─────────────────────────────────

    public function testNotifiesSubscribersWhenPresenceMemberJoins(): void
    {
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'presence-notify-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'User 1'],
        ]);

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $this->subscribe($clientTwo, $socketIdTwo, 'presence-notify-channel', [
            'user_id' => 2,
            'user_info' => ['name' => 'User 2'],
        ]);

        // Client one should receive member_added for user 2
        $msg = $this->recv($clientOne);
        $this->assertNotNull($msg);
        $data = json_decode($msg, associative: true);
        $this->assertSame('pusher_internal:member_added', $data['event']);
        $this->assertStringContainsString('User 2', $data['data']);

        $this->disconnect($clientOne);
        $this->disconnect($clientTwo);
    }

    public function testNotifiesSubscribersWhenPresenceMemberLeaves(): void
    {
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'presence-leave-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'User 1'],
        ]);

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $this->subscribe($clientTwo, $socketIdTwo, 'presence-leave-channel', [
            'user_id' => 2,
            'user_info' => ['name' => 'User 2'],
        ]);

        // Drain the member_added notification on client one
        $this->recv($clientOne, 0.1);

        // Disconnect client two
        $this->disconnect($clientTwo);

        // Client one should receive member_removed for user 2
        $msg = $this->recv($clientOne, 3);
        $this->assertNotNull($msg, 'Expected member_removed notification');
        $data = json_decode($msg, associative: true);
        $this->assertSame('pusher_internal:member_removed', $data['event']);
        $member = json_decode($data['data'], associative: true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('2', $member['user_id']);

        $this->disconnect($clientOne);
    }

    public function testSubscriptionSucceededContainsUniqueUserList(): void
    {
        // Two connections for the same user
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'presence-unique-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'Test User'],
        ]);

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $response = $this->subscribe($clientTwo, $socketIdTwo, 'presence-unique-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'Test User'],
        ]);

        $data = json_decode($response, associative: true);
        $presenceData = json_decode($data['data'], associative: true);
        $this->assertSame(1, $presenceData['presence']['count']);
        $this->assertSame([1], $presenceData['presence']['ids']);

        $this->disconnect($clientOne);
        $this->disconnect($clientTwo);
    }

    // ── Ping/pong ──────────────────────────────────────────────────────

    public function testCanRespondToAPusherPing(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $response = $this->send($client, ['event' => 'pusher:ping']);

        $this->assertNotNull($response);
        $data = json_decode($response, associative: true);
        $this->assertSame('pusher:pong', $data['event']);

        $this->disconnect($client);
    }

    public function testCanHandleWebSocketPingControlFrame(): void
    {
        // Must enable pong frame reception on the client to see the pong response
        $client = new \Swoole\Coroutine\Http\Client($this->getServerHost(), $this->getServerPort());
        $client->set(['open_websocket_pong_frame' => true]);
        $client->upgrade('/app/' . $this->appKey);

        // Drain connection_established
        $client->recv(3);

        // Send a WebSocket ping frame
        $client->push('', WEBSOCKET_OPCODE_PING);

        // Should receive a pong frame back
        $frame = $client->recv(3);
        $this->assertInstanceOf(\Swoole\WebSocket\Frame::class, $frame);
        $this->assertSame(WEBSOCKET_OPCODE_PONG, $frame->opcode);

        $client->close();
    }

    public function testCanHandleWebSocketPongControlFrame(): void
    {
        $client = new \Swoole\Coroutine\Http\Client($this->getServerHost(), $this->getServerPort());
        $client->set(['open_websocket_pong_frame' => true]);
        $client->upgrade('/app/' . $this->appKey);

        // Drain connection_established
        $client->recv(3);

        // Send a WebSocket pong frame
        $client->push('', WEBSOCKET_OPCODE_PONG);

        // No response should come back — pong is a one-way acknowledgment
        $frame = $client->recv(0.5);
        $this->assertFalse($frame);

        $client->close();
    }

    // ── Control frame preference ──────────────────────────────────────

    public function testUsesPusherControlMessagesByDefault(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'test-ping-default-channel');

        $this->pingInactiveConnections();

        // Should receive a Pusher-level ping (not a WS control frame)
        $msg = $this->recv($client, 2);
        $this->assertNotNull($msg, 'Expected Pusher-level ping');
        $data = json_decode($msg, associative: true);
        $this->assertSame('pusher:ping', $data['event']);

        $this->disconnect($client);
    }

    public function testUsesControlFramesWhenClientPrefers(): void
    {
        // Enable both ping and pong frame reception on the client:
        // - pong: to receive the pong response to our initial ping
        // - ping: to receive the server-sent WS ping from PingInactiveConnections
        $client = new \Swoole\Coroutine\Http\Client($this->getServerHost(), $this->getServerPort());
        $client->set([
            'open_websocket_ping_frame' => true,
            'open_websocket_pong_frame' => true,
        ]);
        $client->upgrade('/app/' . $this->appKey);

        // Drain connection_established
        $established = $client->recv(3);
        $socketId = json_decode(json_decode($established->data, true)['data'], true)['socket_id'];

        // Send a WS ping to signal control frame support
        $client->push('', WEBSOCKET_OPCODE_PING);
        // Drain the pong response
        $client->recv(0.1);

        // Subscribe to a channel
        $this->subscribe($client, $socketId, 'test-ping-control-channel');

        $this->pingInactiveConnections();

        // Should receive a WS ping control frame (not Pusher-level)
        $frame = $client->recv(2);
        $this->assertInstanceOf(\Swoole\WebSocket\Frame::class, $frame);
        $this->assertSame(WEBSOCKET_OPCODE_PING, $frame->opcode);

        $client->close();
    }

    public function testCanDisconnectInactiveSubscribers(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'test-prune-channel');

        $this->assertSame(1, $this->readSubscriptionCount($this->appId, 'test-prune-channel'));

        $this->assertPrunedAfterUnansweredPing($client);

        // onClose unsubscribes after the prune job releases the connection.
        usleep(100_000);

        $this->assertSame(0, $this->readSubscriptionCount($this->appId, 'test-prune-channel'));
    }

    public function testCanDisconnectInactiveConnectionsWithoutSubscriptions(): void
    {
        ['client' => $client] = $this->connect();

        $this->assertPrunedAfterUnansweredPing($client);
    }

    // ── Client events (whisper) ────────────────────────────────────────

    public function testCanHandleAClientWhisper(): void
    {
        ['client' => $sender, 'socketId' => $senderSocketId] = $this->connect();
        $this->subscribe($sender, $senderSocketId, 'private-whisper-channel');

        ['client' => $receiver, 'socketId' => $receiverSocketId] = $this->connect();
        $this->subscribe($receiver, $receiverSocketId, 'private-whisper-channel');

        $sender->push(json_encode([
            'event' => 'client-typing',
            'channel' => 'private-whisper-channel',
            'data' => ['user' => 'Joe'],
        ]));

        $msg = $this->recv($receiver);
        $this->assertNotNull($msg);

        $data = json_decode($msg, associative: true);
        $this->assertSame('client-typing', $data['event']);
        $this->assertSame('private-whisper-channel', $data['channel']);
        $this->assertSame(['user' => 'Joe'], $data['data']);

        // Sender should NOT receive their own whisper
        $senderMsg = $this->recv($sender, 0.5);
        $this->assertNull($senderMsg);

        $this->disconnect($sender);
        $this->disconnect($receiver);
    }

    public function testCanHandleAClientWhisperWhenAnotherApplicationHasActiveConnections(): void
    {
        ['client' => $sender, 'socketId' => $senderSocketId] = $this->connect();
        $this->subscribe($sender, $senderSocketId, 'private-whisper-channel');

        ['client' => $receiver, 'socketId' => $receiverSocketId] = $this->connect();
        $this->subscribe($receiver, $receiverSocketId, 'private-whisper-channel');

        // A second per-worker application, since the shared fixture apps enforce connection limits.
        $otherToken = 50000 + (int) env('TEST_TOKEN', 0);
        $otherKey = "reverb-parallel-{$otherToken}";
        ['client' => $otherApplication, 'socketId' => $otherApplicationSocketId] = $this->connect($otherKey);
        $response = $this->subscribe(
            $otherApplication,
            $otherApplicationSocketId,
            'private-whisper-channel',
            key: $otherKey,
            secret: "reverb-parallel-secret-{$otherToken}",
        );
        $this->assertSame('pusher_internal:subscription_succeeded', json_decode($response, associative: true)['event']);

        $sender->push(json_encode([
            'event' => 'client-typing',
            'channel' => 'private-whisper-channel',
            'data' => ['user' => 'Joe'],
        ]));

        $message = $this->recv($receiver);
        $this->assertNotNull($message);

        $data = json_decode($message, associative: true);
        $this->assertSame('client-typing', $data['event']);
        $this->assertSame('private-whisper-channel', $data['channel']);
        $this->assertSame(['user' => 'Joe'], $data['data']);
        $this->assertNull($this->recv($otherApplication, 0.5));

        $this->disconnect($sender);
        $this->disconnect($receiver);
        $this->disconnect($otherApplication);
    }

    // ── Multiple channels ──────────────────────────────────────────────

    public function testCanSubscribeToMultipleChannels(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $this->subscribe($client, $socketId, 'test-multi-1');
        $this->subscribe($client, $socketId, 'test-multi-2');
        $this->subscribe($client, $socketId, 'private-multi-3');
        $this->subscribe($client, $socketId, 'presence-multi-4', [
            'user_id' => 1,
            'user_info' => ['name' => 'Test User'],
        ]);

        // Verify all channels are occupied via HTTP API
        $result = $this->signedServerRequest('channels');
        $body = json_decode($result['body'], associative: true);

        $this->assertArrayHasKey('test-multi-1', $body['channels']);
        $this->assertArrayHasKey('test-multi-2', $body['channels']);
        $this->assertArrayHasKey('private-multi-3', $body['channels']);
        $this->assertArrayHasKey('presence-multi-4', $body['channels']);

        $this->disconnect($client);
    }

    public function testCanSubscribeMultipleConnectionsToSameChannel(): void
    {
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'shared-channel');

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $this->subscribe($clientTwo, $socketIdTwo, 'shared-channel');

        // Verify subscription count via HTTP API
        $result = $this->signedServerRequest('channels/shared-channel?info=subscription_count');
        $body = json_decode($result['body'], associative: true);
        $this->assertSame(2, $body['subscription_count']);

        $this->disconnect($clientOne);
        $this->disconnect($clientTwo);
    }

    public function testCanSubscribeMultipleConnectionsToMultipleChannels(): void
    {
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'multi-test-channel');
        $this->subscribe($clientOne, $socketIdOne, 'multi-test-channel-2');
        $this->subscribe($clientOne, $socketIdOne, 'private-multi-test-channel-3');
        $this->subscribe($clientOne, $socketIdOne, 'presence-multi-test-channel-4', [
            'user_id' => 1,
            'user_info' => ['name' => 'Test User 1'],
        ]);

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $this->subscribe($clientTwo, $socketIdTwo, 'multi-test-channel');
        $this->subscribe($clientTwo, $socketIdTwo, 'private-multi-test-channel-3');

        // Drain member_added on client one for the presence channel (client two didn't join it)
        // No drain needed — client two didn't subscribe to presence-multi-test-channel-4

        // Verify counts via HTTP API
        $result = $this->signedServerRequest('channels/multi-test-channel?info=subscription_count');
        $body = json_decode($result['body'], associative: true);
        $this->assertSame(2, $body['subscription_count']);

        $result = $this->signedServerRequest('channels/multi-test-channel-2?info=subscription_count');
        $body = json_decode($result['body'], associative: true);
        $this->assertSame(1, $body['subscription_count']);

        $result = $this->signedServerRequest('channels/private-multi-test-channel-3?info=subscription_count');
        $body = json_decode($result['body'], associative: true);
        $this->assertSame(2, $body['subscription_count']);

        $result = $this->signedServerRequest('channels/presence-multi-test-channel-4?info=user_count');
        $body = json_decode($result['body'], associative: true);
        $this->assertSame(1, $body['user_count']);

        $this->disconnect($clientOne);
        $this->disconnect($clientTwo);
    }

    // ── Channel removal ────────────────────────────────────────────────

    public function testRemovesChannelWhenNoSubscribersRemain(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'test-remove-channel');

        // Verify channel exists
        $result = $this->signedServerRequest('channels/test-remove-channel?info=subscription_count');
        $body = json_decode($result['body'], associative: true);
        $this->assertTrue($body['occupied']);

        // Unsubscribe
        $client->push(json_encode([
            'event' => 'pusher:unsubscribe',
            'data' => ['channel' => 'test-remove-channel'],
        ]));

        // Small delay for server to process
        usleep(100_000);

        // Verify channel is gone
        $result = $this->signedServerRequest('channels/test-remove-channel?info=subscription_count');
        $body = json_decode($result['body'], associative: true);
        $this->assertFalse($body['occupied']);

        $this->disconnect($client);
    }

    // ── Message size limits ────────────────────────────────────────────

    public function testRejectsMessagesOverTheMaxAllowedSize(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $client->set(['open_websocket_close_frame' => true]);

        // max_message_size is 10000 in the test server config
        $client->push(json_encode([
            'event' => 'pusher:subscribe',
            'data' => [
                'channel' => 'my-channel',
                'channel_data' => json_encode([str_repeat('a', 10_100)]),
            ],
        ]));

        $frame = $client->recv(2);
        $this->assertInstanceOf(CloseFrame::class, $frame, 'Expected the connection to be closed for an oversized message');
        $this->assertSame(WEBSOCKET_CLOSE_MESSAGE_TOO_BIG, $frame->code);
        $this->assertSame('Maximum message size exceeded', $frame->reason);

        $this->disconnect($client);
    }

    public function testAllowsMessagesWithinTheMaxAllowedSize(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        // Send a message well within the 10000 byte limit
        $response = $this->send($client, [
            'event' => 'pusher:subscribe',
            'data' => ['channel' => 'size-ok-channel'],
        ]);

        $this->assertNotNull($response);
        $data = json_decode($response, associative: true);
        $this->assertSame('pusher_internal:subscription_succeeded', $data['event']);

        $this->disconnect($client);
    }

    // ── Connection limits and origin validation ────────────────────────

    public function testCanHandleConnectionsToDifferentApplications(): void
    {
        // App 1 (default)
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect('reverb-key');
        $this->assertNotEmpty($socketIdOne);
        $this->disconnect($clientOne);

        // App 2
        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect('reverb-key-2');
        $this->assertNotEmpty($socketIdTwo);
        $this->disconnect($clientTwo);
    }

    public function testCannotConnectFromAnInvalidOrigin(): void
    {
        // App 3 (987654) only allows 'laravel.com' origins
        $client = new \Swoole\Coroutine\Http\Client($this->getServerHost(), $this->getServerPort());
        $client->setHeaders(['Origin' => 'http://not-allowed.com']);
        $client->upgrade('/app/reverb-key-3');

        $frame = $client->recv(3);
        $this->assertNotFalse($frame);

        $data = json_decode($frame->data, associative: true);
        $this->assertSame('pusher:error', $data['event']);
        $this->assertStringContainsString('4009', $data['data']);

        $client->recv(1);
        $this->assertFalse($client->connected);

        $client->close();
    }

    public function testCanConnectFromAValidOrigin(): void
    {
        // App 3 (987654) allows 'laravel.com' origins
        $client = new \Swoole\Coroutine\Http\Client($this->getServerHost(), $this->getServerPort());
        $client->setHeaders(['Origin' => 'http://laravel.com']);
        $client->upgrade('/app/reverb-key-3');

        $frame = $client->recv(3);
        $this->assertNotFalse($frame);

        $data = json_decode($frame->data, associative: true);
        $this->assertSame('pusher:connection_established', $data['event']);

        $client->close();
    }

    #[DataProvider('existingConnectionProvider')]
    public function testCannotConnectWhenOverTheMaxConnectionLimit(bool $subscribed): void
    {
        // App 2 (654321) has max_connections=1
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect('reverb-key-2');

        if ($subscribed) {
            $this->subscribe($clientOne, $socketIdOne, 'test-channel');
        }

        // Second connection should be rejected
        $client = new \Swoole\Coroutine\Http\Client($this->getServerHost(), $this->getServerPort());
        $client->upgrade('/app/reverb-key-2');

        $frame = $client->recv(3);
        $this->assertNotFalse($frame);

        $data = json_decode($frame->data, associative: true);
        $this->assertSame('pusher:error', $data['event']);

        $errorData = json_decode($data['data'], associative: true);
        $this->assertSame(4004, $errorData['code']);

        $client->recv(1);
        $this->assertFalse($client->connected);

        $client->close();
        $this->disconnect($clientOne);
    }

    /**
     * Provide whether the existing connection has a subscription.
     */
    public static function existingConnectionProvider(): array
    {
        return [
            'subscribed' => [true],
            'unsubscribed' => [false],
        ];
    }

    public function testFreesConnectionQuotaWhenAConnectionCloses(): void
    {
        // App 2 (654321) has max_connections=1
        ['client' => $client] = $this->connect('reverb-key-2');
        $this->disconnect($client);

        // Give the server a moment to handle the closed socket.
        usleep(100_000);

        ['client' => $client] = $this->connect('reverb-key-2');
        $this->disconnect($client);
    }

    // ── HTTP API ───────────────────────────────────────────────────────

    public function testHealthCheckEndpoint(): void
    {
        $client = new \Swoole\Coroutine\Http\Client($this->getServerHost(), $this->getServerPort());
        $client->get('/up');

        $this->assertSame(200, $client->getStatusCode());
        $this->assertSame('{"health":"OK"}', $client->getBody());

        $client->close();
    }

    public function testHttpApiReturns401WithoutSignature(): void
    {
        $client = new \Swoole\Coroutine\Http\Client($this->getServerHost(), $this->getServerPort());
        $client->get('/apps/123456/channels');

        $this->assertSame(401, $client->getStatusCode());

        $client->close();
    }

    public function testHttpApiCanTriggerEvents(): void
    {
        ['client' => $wsClient, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($wsClient, $socketId, 'api-trigger-channel');

        $result = $this->signedServerPostRequest('events', [
            'name' => 'TestEvent',
            'channel' => 'api-trigger-channel',
            'data' => json_encode(['hello' => 'world']),
        ]);

        $this->assertSame(200, $result['status']);

        $msg = $this->recv($wsClient);
        $this->assertNotNull($msg);
        $data = json_decode($msg, associative: true);
        $this->assertSame('TestEvent', $data['event']);

        $this->disconnect($wsClient);
    }

    public function testHttpApiReturnsConnectionCount(): void
    {
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'conn-count-channel');

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $this->subscribe($clientTwo, $socketIdTwo, 'conn-count-channel');

        $result = $this->signedServerRequest('connections');
        $body = json_decode($result['body'], associative: true);
        $this->assertSame(2, $body['connections']);

        $this->disconnect($clientOne);
        $this->disconnect($clientTwo);
    }

    public function testHttpApiReturnsChannelUsers(): void
    {
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'presence-users-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'Alice'],
        ]);

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $this->subscribe($clientTwo, $socketIdTwo, 'presence-users-channel', [
            'user_id' => 2,
            'user_info' => ['name' => 'Bob'],
        ]);

        // Drain member_added on client one
        $this->recv($clientOne, 0.1);

        $result = $this->signedServerRequest('channels/presence-users-channel/users');
        $body = json_decode($result['body'], associative: true);
        $this->assertCount(2, $body['users']);

        $ids = array_column($body['users'], 'id');
        $this->assertContains(1, $ids);
        $this->assertContains(2, $ids);

        $this->disconnect($clientOne);
        $this->disconnect($clientTwo);
    }

    public function testHttpApiCanExcludeSocketId(): void
    {
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'exclude-channel');

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $this->subscribe($clientTwo, $socketIdTwo, 'exclude-channel');

        // Trigger event excluding client one
        $this->signedServerPostRequest('events', [
            'name' => 'TestEvent',
            'channel' => 'exclude-channel',
            'data' => json_encode(['test' => true]),
            'socket_id' => $socketIdOne,
        ]);

        // Client two should receive it
        $msgTwo = $this->recv($clientTwo);
        $this->assertNotNull($msgTwo);

        // Client one should NOT receive it
        $msgOne = $this->recv($clientOne, 0.5);
        $this->assertNull($msgOne);

        $this->disconnect($clientOne);
        $this->disconnect($clientTwo);
    }

    // ── Content-Length headers ─────────────────────────────────────────

    public function testEventsEndpointSendsContentLengthHeader(): void
    {
        $result = $this->signedServerPostRequest('events', [
            'name' => 'NewEvent',
            'channel' => 'test-channel',
            'data' => json_encode(['some' => 'data']),
        ]);

        $this->assertSame(200, $result['status']);
        $this->assertSame('2', $result['headers']['content-length']);
    }

    public function testBatchEventsEndpointSendsContentLengthHeader(): void
    {
        $result = $this->signedServerPostRequest('batch_events', ['batch' => [
            ['name' => 'NewEvent', 'channel' => 'test-channel', 'data' => json_encode(['some' => 'data'])],
        ]]);

        $this->assertSame(200, $result['status']);
        $this->assertSame('12', $result['headers']['content-length']);
    }

    public function testChannelsEndpointSendsContentLengthHeader(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'test-cl-channel');

        $result = $this->signedServerRequest('channels?info=user_count');

        $this->assertSame(200, $result['status']);
        $this->assertArrayHasKey('content-length', $result['headers']);
        $this->assertSame((string) strlen($result['body']), $result['headers']['content-length']);

        $this->disconnect($client);
    }

    public function testChannelUsersEndpointSendsContentLengthHeader(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'presence-cl-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'Taylor'],
        ]);

        $result = $this->signedServerRequest('channels/presence-cl-channel/users');

        $this->assertSame(200, $result['status']);
        $this->assertArrayHasKey('content-length', $result['headers']);
        $this->assertSame((string) strlen($result['body']), $result['headers']['content-length']);

        $this->disconnect($client);
    }

    public function testConnectionsEndpointSendsContentLengthHeader(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'test-conn-cl-channel');

        $result = $this->signedServerRequest('connections');

        $this->assertSame(200, $result['status']);
        $this->assertArrayHasKey('content-length', $result['headers']);
        $this->assertSame((string) strlen($result['body']), $result['headers']['content-length']);

        $this->disconnect($client);
    }

    // ── Webhooks ──────────────────────────────────────────────────────

    public function testWebhookDispatchedForChannelOccupied(): void
    {
        $this->resetQueueFake();

        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'webhook-occupy-channel');

        // Small delay for server to process the webhook dispatch
        usleep(100_000);

        $jobs = $this->getQueuedWebhookJobs();

        $this->assertNotEmpty($jobs, 'Expected channel_occupied webhook');
        $occupiedJob = collect($jobs)->firstWhere('event', 'channel_occupied');
        $this->assertNotNull($occupiedJob);
        $this->assertSame('webhook-occupy-channel', $occupiedJob['channel']);
        $this->assertSame($this->appKey, $occupiedJob['appKey']);

        $this->disconnect($client);
    }

    public function testWebhookDispatchedForChannelVacated(): void
    {
        $this->resetQueueFake();

        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'webhook-vacate-channel');

        // Unsubscribe to vacate the channel
        $client->push(json_encode([
            'event' => 'pusher:unsubscribe',
            'data' => ['channel' => 'webhook-vacate-channel'],
        ]));
        usleep(100_000);

        $jobs = $this->getQueuedWebhookJobs();

        $vacatedJob = collect($jobs)->firstWhere('event', 'channel_vacated');
        $this->assertNotNull($vacatedJob, 'Expected channel_vacated webhook');
        $this->assertSame('webhook-vacate-channel', $vacatedJob['channel']);

        $this->disconnect($client);
    }

    public function testWebhookDispatchedForMemberAdded(): void
    {
        $this->resetQueueFake();

        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'presence-webhook-member-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'User 1'],
        ]);

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $this->subscribe($clientTwo, $socketIdTwo, 'presence-webhook-member-channel', [
            'user_id' => 2,
            'user_info' => ['name' => 'User 2'],
        ]);

        usleep(100_000);

        $jobs = $this->getQueuedWebhookJobs();

        $memberAddedJobs = collect($jobs)->where('event', 'member_added')->values();
        $this->assertGreaterThanOrEqual(1, $memberAddedJobs->count(), 'Expected member_added webhook');

        $this->disconnect($clientOne);
        $this->disconnect($clientTwo);
    }

    public function testWebhookDispatchedForMemberRemoved(): void
    {
        $this->resetQueueFake();

        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'presence-webhook-remove-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'User 1'],
        ]);

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $this->subscribe($clientTwo, $socketIdTwo, 'presence-webhook-remove-channel', [
            'user_id' => 2,
            'user_info' => ['name' => 'User 2'],
        ]);

        // Drain member_added on client one
        $this->recv($clientOne, 0.1);

        // Disconnect client two to trigger member_removed
        $this->disconnect($clientTwo);
        usleep(200_000);

        $jobs = $this->getQueuedWebhookJobs();

        $memberRemovedJob = collect($jobs)->firstWhere('event', 'member_removed');
        $this->assertNotNull($memberRemovedJob, 'Expected member_removed webhook');
        $this->assertSame('presence-webhook-remove-channel', $memberRemovedJob['channel']);

        $this->disconnect($clientOne);
    }

    public function testWebhookDispatchedForClientEvent(): void
    {
        $this->resetQueueFake();

        ['client' => $sender, 'socketId' => $senderSocketId] = $this->connect();
        $this->subscribe($sender, $senderSocketId, 'private-webhook-client-channel');

        ['client' => $receiver, 'socketId' => $receiverSocketId] = $this->connect();
        $this->subscribe($receiver, $receiverSocketId, 'private-webhook-client-channel');

        // Send a client event
        $sender->push(json_encode([
            'event' => 'client-typing',
            'channel' => 'private-webhook-client-channel',
            'data' => ['user' => 'Joe'],
        ]));
        usleep(100_000);

        $jobs = $this->getQueuedWebhookJobs();

        $clientEventJob = collect($jobs)->firstWhere('event', 'client_event');
        $this->assertNotNull($clientEventJob, 'Expected client_event webhook');
        $this->assertSame('private-webhook-client-channel', $clientEventJob['channel']);

        $this->disconnect($sender);
        $this->disconnect($receiver);
    }

    public function testWebhookIncludesIdempotencyKey(): void
    {
        $this->resetQueueFake();

        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'webhook-idempotency-channel');

        usleep(100_000);

        $jobs = $this->getQueuedWebhookJobs();

        $this->assertNotEmpty($jobs, 'Expected at least one webhook');
        $occupiedJob = collect($jobs)->firstWhere('event', 'channel_occupied');
        $this->assertNotNull($occupiedJob);
        $this->assertNotEmpty($occupiedJob['webhookId']);
        $this->assertSame(36, strlen($occupiedJob['webhookId']));

        $this->disconnect($client);
    }

    public function testDrainCleansUpSharedStateCounters(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'drain-counter-test');

        // Subscription counter should be 1
        $count = $this->readSubscriptionCount($this->appId, 'drain-counter-test');
        $this->assertSame(1, $count);

        // Drain all connections
        $this->triggerDrain();
        usleep(100_000);

        $count = $this->readSubscriptionCount($this->appId, 'drain-counter-test');
        $this->assertSame(0, $count);
    }

    public function testDrainReleasesConnectionSlots(): void
    {
        // reverb-key-2 app has max_connections=1
        ['client' => $client] = $this->connect('reverb-key-2');

        // Drain — should release the slot
        $this->triggerDrain();
        usleep(100_000);

        // Should be able to connect again (slot released by drain)
        ['client' => $newClient] = $this->connect('reverb-key-2');

        $this->disconnect($newClient);
    }

    /**
     * Assert that an unanswered ping gets the client pruned.
     */
    protected function assertPrunedAfterUnansweredPing(Client $client): void
    {
        $this->pingInactiveConnections();

        $this->assertSame('{"event":"pusher:ping"}', $this->recv($client, 2));

        $this->pruneStaleConnections();

        // The server's scheduled ping job may ping the inactive connection again before the error.
        $this->assertSame(
            ['event' => 'pusher:error', 'data' => '{"code":4201,"message":"Pong reply not received in time"}'],
            $this->receiveEvent($client, 'pusher:error', 2),
        );

        $client->recv(1);
        $this->assertFalse($client->connected);
        $client->close();
    }

    /**
     * Age this test app's connections and ping the inactive ones.
     */
    protected function pingInactiveConnections(): void
    {
        $httpClient = new Client($this->getServerHost(), $this->getServerPort());
        $httpClient->post('/_test/ping-inactive/' . $this->appId, '');
        $this->assertSame(200, $httpClient->getStatusCode());
        $httpClient->close();
    }

    /**
     * Prune the connections left stale by an unanswered ping.
     */
    protected function pruneStaleConnections(): void
    {
        $httpClient = new Client($this->getServerHost(), $this->getServerPort());
        $httpClient->post('/_test/prune-stale', '');
        $this->assertSame(200, $httpClient->getStatusCode());
        $httpClient->close();
    }

    /**
     * Trigger the drain endpoint on the test server.
     */
    protected function triggerDrain(): void
    {
        $httpClient = new \Swoole\Coroutine\Http\Client($this->getServerHost(), $this->getServerPort());
        $httpClient->post('/_test/drain-connections', '');
        $this->assertSame(200, $httpClient->getStatusCode());
        $httpClient->close();
    }

    /**
     * Read a channel subscription count through the shared-state contract.
     */
    protected function readSubscriptionCount(string $appId, string $channel): int
    {
        $httpClient = new \Swoole\Coroutine\Http\Client($this->getServerHost(), $this->getServerPort());
        $httpClient->get(sprintf(
            '/_test/subscriptions/%s/%s',
            rawurlencode($appId),
            rawurlencode($channel),
        ));

        $body = json_decode($httpClient->body, associative: true);
        $httpClient->close();

        return (int) $body['count'];
    }
}
