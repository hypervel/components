<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Reverb;

use function json_decode;
use function json_encode;

/**
 * End-to-end integration tests for Reverb with Redis scaling enabled.
 *
 * Requires a running Redis-enabled test server:
 *   REVERB_SERVER_PORT=19511 REVERB_SCALING_ENABLED=true php tests/Integration/Reverb/Fixtures/server.php
 * Tests skip unless TEST_SERVER_HOST is set.
 */
class RedisServerTest extends ReverbRedisIntegrationTestCase
{
    protected int $serverPort = 19511;

    // ── Broadcast via Redis pub/sub ────────────────────────────────────

    public function testCanPublishAndSubscribeToATriggeredEventViaRedis(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'presence-redis-broadcast-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'Test User'],
        ]);

        $this->triggerEvent(
            'presence-redis-broadcast-channel',
            'App\Events\TestEvent',
            ['foo' => 'bar'],
        );

        $message = $this->receiveEvent($client, 'App\Events\TestEvent');
        $this->assertNotNull($message, 'Expected broadcast via Redis pub/sub');
        $this->assertSame('presence-redis-broadcast-channel', $message['channel']);

        $this->disconnect($client);
    }

    public function testCanPublishAndSubscribeToAClientWhisperViaRedis(): void
    {
        ['client' => $sender, 'socketId' => $senderSocketId] = $this->connect();
        $this->subscribe($sender, $senderSocketId, 'private-redis-whisper-channel');

        ['client' => $receiver, 'socketId' => $receiverSocketId] = $this->connect();
        $this->subscribe($receiver, $receiverSocketId, 'private-redis-whisper-channel');

        $sender->push(json_encode([
            'event' => 'client-typing',
            'channel' => 'private-redis-whisper-channel',
            'data' => ['user' => 'Joe'],
        ]));

        $message = $this->receiveEvent($receiver, 'client-typing');
        $this->assertNotNull($message, 'Expected whisper via Redis pub/sub');
        $this->assertSame('private-redis-whisper-channel', $message['channel']);

        // Sender should NOT receive their own whisper
        $messages = $this->receiveMatchingEvents($sender, 'client-typing', 0.5);
        $this->assertCount(0, $messages);

        $this->disconnect($sender);
        $this->disconnect($receiver);
    }

    // ── Terminate via Redis pub/sub ────────────────────────────────────

    public function testTerminatesUserAcrossServersViaRedis(): void
    {
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'presence-redis-terminate-channel', [
            'user_id' => '789',
            'user_info' => ['name' => 'User 789'],
        ]);

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $this->subscribe($clientTwo, $socketIdTwo, 'presence-redis-terminate-channel', [
            'user_id' => '987',
            'user_info' => ['name' => 'User 987'],
        ]);

        // Drain member_added on client one.
        $message = $this->receiveMemberAdded($clientOne, '987');
        $this->assertNotNull($message, 'Client one did not receive member_added for user 987');

        // Terminate user 987 via HTTP API
        $result = $this->signedServerPostRequest('users/987/terminate_connections');
        $this->assertSame(200, $result['status']);
        $this->assertSame('{}', $result['body']);

        // Verify client one still connected; member_removed may arrive before
        // the triggered event depending on processing order.
        $this->triggerEvent(
            'presence-redis-terminate-channel',
            'StillAlive',
            ['check' => true],
        );

        $message = $this->receiveEvent($clientOne, 'StillAlive');
        $this->assertNotNull($message, 'Client one should still be connected and receive events');

        $this->disconnect($clientOne);
        $this->disconnect($clientTwo);
    }

    // ── Basic connectivity with Redis scaling ──────────────────────────

    public function testCanConnectAndSubscribeWithRedisScaling(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $response = $this->subscribe($client, $socketId, 'redis-basic-channel');

        $data = json_decode($response, associative: true);
        $this->assertSame('pusher_internal:subscription_succeeded', $data['event']);

        // Verify via HTTP API
        $result = $this->signedServerRequest('channels/redis-basic-channel?info=subscription_count');
        $body = json_decode($result['body'], associative: true);
        $this->assertTrue($body['occupied']);
        $this->assertSame(1, $body['subscription_count']);

        $this->disconnect($client);
    }

    public function testCanSubscribeToPresenceChannelWithRedisScaling(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();

        $response = $this->subscribe($client, $socketId, 'presence-redis-presence-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'Test User'],
        ]);

        $data = json_decode($response, associative: true);
        $this->assertSame('pusher_internal:subscription_succeeded', $data['event']);

        // Verify user count via HTTP API
        $result = $this->signedServerRequest('channels/presence-redis-presence-channel/users');
        $body = json_decode($result['body'], associative: true);
        $this->assertCount(1, $body['users']);
        $this->assertSame(1, $body['users'][0]['id']);

        $this->disconnect($client);
    }

    public function testPresenceMemberNotificationsWithRedisScaling(): void
    {
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'presence-redis-notify-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'User 1'],
        ]);

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $this->subscribe($clientTwo, $socketIdTwo, 'presence-redis-notify-channel', [
            'user_id' => 2,
            'user_info' => ['name' => 'User 2'],
        ]);

        // Client one should receive member_added for user 2
        $message = $this->receiveMemberAdded($clientOne, 2);
        $this->assertNotNull($message, 'Client one did not receive member_added for user 2');
        $this->assertSame('User 2', $this->decodeEventData($message)['user_info']['name']);

        $this->disconnect($clientTwo);

        $message = $this->receiveMemberRemoved($clientOne, 2);
        $this->assertNotNull($message, 'Client one did not receive member_removed for user 2');

        $this->disconnect($clientOne);
    }

    public function testIncludesExistingMembersInSubscriptionSucceededWhenScaling(): void
    {
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'presence-redis-existing-members-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'User 1'],
        ]);

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $response = $this->subscribe($clientTwo, $socketIdTwo, 'presence-redis-existing-members-channel', [
            'user_id' => 2,
            'user_info' => ['name' => 'User 2'],
        ]);

        $message = $this->decodeEventMessage($response);
        $this->assertSame('pusher_internal:subscription_succeeded', $message['event']);
        $this->assertSame([
            'presence' => [
                'count' => 2,
                'ids' => [1, 2],
                'hash' => [1 => ['name' => 'User 1'], 2 => ['name' => 'User 2']],
            ],
        ], $this->decodeEventData($message));

        $this->disconnect($clientOne);
        $this->disconnect($clientTwo);
    }

    public function testDoesNotCacheInternalEventsOnAPresenceCacheChannelWhenScaling(): void
    {
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'presence-cache-redis-internal-channel', [
            'user_id' => 1,
            'user_info' => ['name' => 'User 1'],
        ]);

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $this->subscribe($clientTwo, $socketIdTwo, 'presence-cache-redis-internal-channel', [
            'user_id' => 2,
            'user_info' => ['name' => 'User 2'],
        ]);

        $this->assertNotNull($this->receiveMemberAdded($clientOne, 2), 'Client one did not receive member_added for user 2');

        // A cached member event would be replayed to the next subscriber instead of a cache miss.
        ['client' => $clientThree, 'socketId' => $socketIdThree] = $this->connect();
        $this->subscribe($clientThree, $socketIdThree, 'presence-cache-redis-internal-channel', [
            'user_id' => 3,
            'user_info' => ['name' => 'User 3'],
        ]);

        $this->assertNotNull($this->receiveEvent($clientThree, 'pusher:cache_miss'), 'Client three did not receive a cache miss');

        $this->disconnect($clientOne);
        $this->disconnect($clientTwo);
        $this->disconnect($clientThree);
    }

    // ── HTTP API with Redis scaling ────────────────────────────────────

    public function testHttpApiConnectionCountWithRedisScaling(): void
    {
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'redis-conn-count-channel');

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $this->subscribe($clientTwo, $socketIdTwo, 'redis-conn-count-channel');

        $result = $this->signedServerRequest('connections');
        $body = json_decode($result['body'], associative: true);
        $this->assertSame(2, $body['connections']);

        $this->disconnect($clientOne);
        $this->disconnect($clientTwo);
    }

    public function testHttpApiChannelsListWithRedisScaling(): void
    {
        ['client' => $client, 'socketId' => $socketId] = $this->connect();
        $this->subscribe($client, $socketId, 'redis-list-channel-one');
        $this->subscribe($client, $socketId, 'redis-list-channel-two');

        $result = $this->signedServerRequest('channels');
        $body = json_decode($result['body'], associative: true);

        $this->assertArrayHasKey('redis-list-channel-one', $body['channels']);
        $this->assertArrayHasKey('redis-list-channel-two', $body['channels']);

        $this->disconnect($client);
    }

    public function testHttpApiSocketIdExclusionWithRedisScaling(): void
    {
        ['client' => $clientOne, 'socketId' => $socketIdOne] = $this->connect();
        $this->subscribe($clientOne, $socketIdOne, 'redis-exclude-channel');

        ['client' => $clientTwo, 'socketId' => $socketIdTwo] = $this->connect();
        $this->subscribe($clientTwo, $socketIdTwo, 'redis-exclude-channel');

        $this->signedServerPostRequest('events', [
            'name' => 'TestEvent',
            'channel' => 'redis-exclude-channel',
            'data' => json_encode(['test' => true]),
            'socket_id' => $socketIdOne,
        ]);

        // Client two should receive it
        $message = $this->receiveEvent($clientTwo, 'TestEvent');
        $this->assertNotNull($message);

        // Client one should NOT receive it
        $messages = $this->receiveMatchingEvents($clientOne, 'TestEvent', 0.5);
        $this->assertCount(0, $messages);

        $this->disconnect($clientOne);
        $this->disconnect($clientTwo);
    }
}
