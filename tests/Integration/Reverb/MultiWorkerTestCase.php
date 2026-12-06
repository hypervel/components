<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Reverb;

use Swoole\Coroutine\Http\Client;
use Swoole\WebSocket\Frame;

use function array_keys;
use function count;
use function json_decode;
use function json_encode;
use function microtime;
use function rawurlencode;
use function sprintf;
use function usleep;

/**
 * Base test case for multi-worker Reverb integration tests.
 *
 * Connects to port 19512 (SWOOLE_PROCESS, worker_num=2, no scaling).
 * Provides worker-aware connect helpers for deterministic cross-worker testing.
 *
 * Start it with: REVERB_SERVER_PORT=19512 REVERB_TEST_WORKER_NUM=2 php tests/Integration/Reverb/Fixtures/server.php
 */
abstract class MultiWorkerTestCase extends ReverbIntegrationTestCase
{
    protected int $serverPort = 19512;

    /**
     * Connect and retrieve the worker ID that owns the connection.
     *
     * Sends a test-only pusher:test_worker_id event after connecting.
     * The test server responds with the owning worker's ID.
     *
     * @return array{client: Client, socketId: string, workerId: int}
     */
    protected function connect(?string $appKey = null): array
    {
        $result = parent::connect($appKey);

        $result['client']->push(json_encode(['event' => 'pusher:test_worker_id']));

        $frame = $result['client']->recv(3);
        $this->assertInstanceOf(Frame::class, $frame, 'Did not receive test_worker_id response');

        $data = json_decode($frame->data, associative: true);
        $this->assertSame('pusher:test_worker_id', $data['event']);

        $workerData = json_decode($data['data'], associative: true);
        $result['workerId'] = (int) $workerData['worker_id'];

        return $result;
    }

    /**
     * Connect clients until at least two different workers are represented.
     *
     * Subscribes each client to the given channel. Returns all connections
     * grouped by worker ID, or fails the test if distribution cannot be
     * achieved within 20 attempts.
     *
     * @return array{connections: list<array{client: Client, socketId: string, workerId: int}>, workers: list<int>}
     */
    protected function connectOnDifferentWorkers(string $channel, ?array $userData = null): array
    {
        $connections = [];
        $workersSeen = [];

        for ($i = 0; $i < 20; ++$i) {
            $conn = $this->connect();
            $this->subscribe($conn['client'], $conn['socketId'], $channel, $userData);
            $connections[] = $conn;
            $workersSeen[$conn['workerId']] = true;

            if (count($workersSeen) >= 2) {
                return ['connections' => $connections, 'workers' => array_keys($workersSeen)];
            }
        }

        $this->fail('Could not distribute connections across multiple workers after 20 attempts');
    }

    /**
     * Connect a client that lands on a different worker than the given one.
     *
     * Keeps connecting until a connection on a different worker is found.
     * Fails the test if distribution cannot be achieved within 20 attempts.
     *
     * @return array{client: Client, socketId: string, workerId: int}
     */
    protected function connectOnDifferentWorkerThan(int $avoidWorkerId): array
    {
        for ($i = 0; $i < 20; ++$i) {
            $conn = $this->connect();

            if ($conn['workerId'] !== $avoidWorkerId) {
                return $conn;
            }

            // Wrong worker — disconnect and try again
            $this->disconnect($conn['client']);
        }

        $this->fail('Could not connect to a different worker after 20 attempts');
    }

    /**
     * Read a channel subscription count through the shared-state contract.
     */
    protected function readSubscriptionCount(string $appId, string $channel): int
    {
        $httpClient = new Client($this->getServerHost(), $this->getServerPort());
        $httpClient->get(sprintf(
            '/_test/subscriptions/%s/%s',
            rawurlencode($appId),
            rawurlencode($channel),
        ));

        $body = json_decode($httpClient->body, associative: true);
        $httpClient->close();

        return (int) $body['count'];
    }

    /**
     * Wait for a channel subscription count to match the expected value.
     */
    protected function waitForSubscriptionCount(
        string $appId,
        string $channel,
        int $expected,
        float $timeout = 5,
    ): int {
        $deadline = microtime(true) + $timeout;

        do {
            $value = $this->readSubscriptionCount($appId, $channel);

            if ($value === $expected) {
                return $value;
            }

            usleep(10_000);
        } while (microtime(true) < $deadline);

        return $this->readSubscriptionCount($appId, $channel);
    }
}
