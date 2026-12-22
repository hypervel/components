<?php

declare(strict_types=1);

namespace Hypervel\Tests\Redis\Operations;

use Hypervel\Redis\Exceptions\InvalidRedisConnectionException;
use Hypervel\Redis\Operations\SafeScan;
use Hypervel\Redis\RedisConnection;
use Hypervel\Tests\Redis\Fixtures\FakeRedisClient;
use Hypervel\Tests\Redis\Fixtures\FakeRedisClusterClient;
use Hypervel\Tests\Redis\Fixtures\PhpRedisClusterConnectionStub;
use Hypervel\Tests\Redis\Fixtures\PhpRedisConnectionStub;
use Hypervel\Tests\TestCase;
use LogicException;
use Redis;
use RedisException;

use function iterator_to_array;

/**
 * Tests for SafeScan - memory-efficient SCAN with OPT_PREFIX handling.
 */
class SafeScanTest extends TestCase
{
    /**
     * Create a RedisConnection wrapping a FakeRedisClient for testing.
     */
    private function createConnection(FakeRedisClient $client): RedisConnection
    {
        $connection = new PhpRedisConnectionStub;
        $connection->setActiveConnection($client);

        return $connection;
    }

    public function testScanRejectsTransformedConnections(): void
    {
        $connection = $this->createConnection(new FakeRedisClient);
        $connection->shouldTransform();

        $this->expectException(InvalidRedisConnectionException::class);
        $this->expectExceptionMessageIsOrContains('SafeScan requires a raw Redis connection.');

        new SafeScan($connection, '');
    }

    public function testAnOpenPipelinePreventsTheNextScanPage(): void
    {
        $client = new FakeRedisClient(scanResults: [
            ['keys' => ['first'], 'iterator' => 42],
            ['keys' => ['second'], 'iterator' => 0],
        ]);
        $keys = (new SafeScan($this->createConnection($client), ''))->execute('*');
        $this->assertSame('first', $keys->current());

        $client->pipeline();
        try {
            $keys->next();
            $this->fail('Expected a scan on a queueing connection to fail.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('immediate replies', $exception->getMessage());
        }
        $this->assertCount(1, $client->getScanCalls());
    }

    public function testScanReturnsMatchingKeys(): void
    {
        $client = new FakeRedisClient(
            scanResults: [
                ['keys' => ['cache:users:1', 'cache:users:2'], 'iterator' => 0],
            ],
        );

        $safeScan = new SafeScan($this->createConnection($client), '');
        $keys = iterator_to_array($safeScan->execute('cache:users:*'));

        $this->assertSame(['cache:users:1', 'cache:users:2'], $keys);

        // Verify scan was called with correct pattern
        $this->assertSame(1, $client->getScanCallCount());
        $this->assertSame('cache:users:*', $client->getScanCalls()[0]['pattern']);
    }

    public function testScanPrependsOptPrefixToPattern(): void
    {
        $client = new FakeRedisClient(
            scanResults: [
                ['keys' => ['myapp:cache:users:1'], 'iterator' => 0],
            ],
            optPrefix: 'myapp:',
        );

        $safeScan = new SafeScan($this->createConnection($client), 'myapp:');
        $keys = iterator_to_array($safeScan->execute('cache:users:*'));

        // Returned keys should have prefix stripped
        $this->assertSame(['cache:users:1'], $keys);

        // Verify scan was called with OPT_PREFIX prepended to pattern
        $this->assertSame('myapp:cache:users:*', $client->getScanCalls()[0]['pattern']);
    }

    public function testScanStripsOptPrefixFromReturnedKeys(): void
    {
        $client = new FakeRedisClient(
            scanResults: [
                ['keys' => ['prefix:cache:key1', 'prefix:cache:key2', 'prefix:cache:key3'], 'iterator' => 0],
            ],
            optPrefix: 'prefix:',
        );

        $safeScan = new SafeScan($this->createConnection($client), 'prefix:');
        $keys = iterator_to_array($safeScan->execute('cache:*'));

        // Keys should have prefix stripped so they work with other phpredis commands
        $this->assertSame(['cache:key1', 'cache:key2', 'cache:key3'], $keys);
    }

    public function testScanHandlesEmptyResults(): void
    {
        $client = new FakeRedisClient(
            scanResults: [
                ['keys' => [], 'iterator' => 0],
            ],
        );

        $safeScan = new SafeScan($this->createConnection($client), '');
        $keys = iterator_to_array($safeScan->execute('cache:nonexistent:*'));

        $this->assertSame([], $keys);
    }

    public function testScanIgnoresAnEarlierErrorWhenTheNextPageFails(): void
    {
        $client = new FakeRedisClient(scanResults: [
            ['keys' => ['first'], 'iterator' => 42],
        ]);
        $keys = (new SafeScan($this->createConnection($client), ''))->execute('cache:*');
        $this->assertSame('first', $keys->current());
        $client->setFakeLastError('WRONGTYPE from another command');

        $this->expectException(RedisException::class);
        $this->expectExceptionMessageIs('Redis SCAN failed.');

        $keys->next();
    }

    public function testScanIteratesMultipleBatches(): void
    {
        $client = new FakeRedisClient(
            scanResults: [
                ['keys' => ['cache:key1', 'cache:key2'], 'iterator' => 42],  // More to scan
                ['keys' => ['cache:key3'], 'iterator' => 0],                  // Done
            ],
        );

        $safeScan = new SafeScan($this->createConnection($client), '');
        $keys = iterator_to_array($safeScan->execute('cache:*'));

        $this->assertSame(['cache:key1', 'cache:key2', 'cache:key3'], $keys);
        $this->assertSame(2, $client->getScanCallCount());
    }

    public function testScanPreservesLogicalPatternsStartingWithTheConnectionPrefix(): void
    {
        $client = new FakeRedisClient(
            scanResults: [
                ['keys' => ['myapp:myapp:cache:key1'], 'iterator' => 0],
            ],
            optPrefix: 'myapp:',
        );

        $safeScan = new SafeScan($this->createConnection($client), 'myapp:');

        $keys = iterator_to_array($safeScan->execute('myapp:cache:*'));

        $this->assertSame(['myapp:cache:key1'], $keys);

        $this->assertSame('myapp:myapp:cache:*', $client->getScanCalls()[0]['pattern']);
    }

    public function testScanReturnsKeyAsIsWhenItDoesNotHavePrefix(): void
    {
        $client = new FakeRedisClient(
            scanResults: [
                // Edge case: Redis somehow returns key without expected prefix
                ['keys' => ['other:key1'], 'iterator' => 0],
            ],
            optPrefix: 'myapp:',
        );

        $safeScan = new SafeScan($this->createConnection($client), 'myapp:');
        $keys = iterator_to_array($safeScan->execute('cache:*'));

        // Key should be returned as-is since it doesn't have the prefix
        $this->assertSame(['other:key1'], $keys);
    }

    public function testScanUsesCustomCount(): void
    {
        $client = new FakeRedisClient(
            scanResults: [
                ['keys' => ['cache:key1'], 'iterator' => 0],
            ],
        );

        $safeScan = new SafeScan($this->createConnection($client), '');
        $keys = iterator_to_array($safeScan->execute('cache:*', 500));

        $this->assertSame(['cache:key1'], $keys);
        $this->assertSame(500, $client->getScanCalls()[0]['count']);
    }

    public function testScanWorksWithEmptyOptPrefix(): void
    {
        $client = new FakeRedisClient(
            scanResults: [
                ['keys' => ['cache:key1', 'cache:key2'], 'iterator' => 0],
            ],
            optPrefix: '',  // No prefix configured
        );

        $safeScan = new SafeScan($this->createConnection($client), '');
        $keys = iterator_to_array($safeScan->execute('cache:*'));

        // No stripping needed when no prefix
        $this->assertSame(['cache:key1', 'cache:key2'], $keys);
    }

    public function testScanHandlesMixedPrefixedAndUnprefixedKeys(): void
    {
        $client = new FakeRedisClient(
            scanResults: [
                ['keys' => ['myapp:cache:key1', 'other:key2', 'myapp:cache:key3'], 'iterator' => 0],
            ],
            optPrefix: 'myapp:',
        );

        $safeScan = new SafeScan($this->createConnection($client), 'myapp:');
        $keys = iterator_to_array($safeScan->execute('cache:*'));

        // Prefixed keys stripped, unprefixed returned as-is
        $this->assertSame(['cache:key1', 'other:key2', 'cache:key3'], $keys);
    }

    public function testScanDefaultCountIs1000(): void
    {
        $client = new FakeRedisClient(
            scanResults: [
                ['keys' => [], 'iterator' => 0],
            ],
        );

        $safeScan = new SafeScan($this->createConnection($client), '');
        iterator_to_array($safeScan->execute('cache:*'));

        $this->assertSame(1000, $client->getScanCalls()[0]['count']);
    }

    // --- Cluster tests ---

    /**
     * Create a PhpRedisClusterConnection wrapping a FakeRedisClusterClient.
     */
    private function createClusterConnection(FakeRedisClusterClient $client): RedisConnection
    {
        $connection = new PhpRedisClusterConnectionStub;
        $connection->setActiveConnection($client);

        return $connection;
    }

    public function testClusterScanIteratesAllMasterNodes(): void
    {
        $client = new FakeRedisClusterClient(
            masters: [['127.0.0.1', 6379], ['127.0.0.1', 6380]],
            scanResults: [
                '127.0.0.1:6379' => [
                    ['keys' => ['key1', 'key2'], 'iterator' => 0],
                ],
                '127.0.0.1:6380' => [
                    ['keys' => ['key3'], 'iterator' => 0],
                ],
            ],
        );

        $safeScan = new SafeScan($this->createClusterConnection($client), '');
        $keys = iterator_to_array($safeScan->execute('*'));

        $this->assertSame(['key1', 'key2', 'key3'], $keys);

        // Verify both nodes were scanned
        $scanCalls = $client->getScanCalls();
        $this->assertCount(2, $scanCalls);
        $this->assertSame(['127.0.0.1', 6379], $scanCalls[0]['node']);
        $this->assertSame(['127.0.0.1', 6380], $scanCalls[1]['node']);
    }

    public function testClusterScanStripsOptPrefix(): void
    {
        $client = new FakeRedisClusterClient(
            masters: [['127.0.0.1', 6379]],
            scanResults: [
                '127.0.0.1:6379' => [
                    ['keys' => ['myapp:cache:key1', 'myapp:cache:key2'], 'iterator' => 0],
                ],
            ],
            optPrefix: 'myapp:',
        );

        $safeScan = new SafeScan($this->createClusterConnection($client), 'myapp:');
        $keys = iterator_to_array($safeScan->execute('cache:*'));

        $this->assertSame(['cache:key1', 'cache:key2'], $keys);
        $this->assertSame('myapp:cache:*', $client->getScanCalls()[0]['pattern']);
    }

    public function testClusterScanHandlesMultipleBatchesPerNode(): void
    {
        $client = new FakeRedisClusterClient(
            masters: [['127.0.0.1', 6379]],
            scanResults: [
                '127.0.0.1:6379' => [
                    ['keys' => ['key1'], 'iterator' => 42],  // More to scan
                    ['keys' => ['key2'], 'iterator' => 0],    // Done
                ],
            ],
        );

        $safeScan = new SafeScan($this->createClusterConnection($client), '');
        $keys = iterator_to_array($safeScan->execute('*'));

        $this->assertSame(['key1', 'key2'], $keys);

        // Two scan calls to the same node
        $this->assertCount(2, $client->getScanCalls());
    }

    public function testClusterScanRejectsAnOpenTransactionBeforeLookingUpMasters(): void
    {
        $client = new class(masters: []) extends FakeRedisClusterClient {
            public function getMode(): int
            {
                return Redis::MULTI;
            }
        };
        $scan = new SafeScan($this->createClusterConnection($client), '');

        try {
            iterator_to_array($scan->execute('*'));
            $this->fail('Expected the scan to reject the open transaction.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('immediate replies', $exception->getMessage());
        }
        $this->assertSame(0, $client->mastersRequested);
    }

    public function testClusterScanHandlesEmptyNodes(): void
    {
        $client = new FakeRedisClusterClient(
            masters: [['127.0.0.1', 6379], ['127.0.0.1', 6380]],
            scanResults: [
                '127.0.0.1:6379' => [
                    ['keys' => [], 'iterator' => 0],
                ],
                '127.0.0.1:6380' => [
                    ['keys' => ['key1'], 'iterator' => 0],
                ],
            ],
        );

        $safeScan = new SafeScan($this->createClusterConnection($client), '');
        $keys = iterator_to_array($safeScan->execute('*'));

        $this->assertSame(['key1'], $keys);
    }
}
