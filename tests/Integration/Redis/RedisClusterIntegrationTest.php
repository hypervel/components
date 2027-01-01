<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Redis;

use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Redis\Pool\PoolManager;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisProxy;
use Hypervel\Redis\RedisRequirements;
use Hypervel\Support\Facades\Redis;
use Hypervel\Testbench\TestCase;
use Redis as PhpRedis;
use RedisCluster;
use RedisClusterException;

use function array_merge;
use function array_push;
use function array_unique;
use function ksort;
use function sort;

class RedisClusterIntegrationTest extends TestCase
{
    use InteractsWithRedis;

    protected function setUp(): void
    {
        parent::setUp();

        if (! $this->usingRedisCluster()) {
            $this->markTestSkipped('These behaviors are specific to Redis Cluster.');
        }
    }

    public function testRequirementsCheckIndexedStoresWithOnePooledConnection(): void
    {
        $redis = $this->maxOneRedisConnection('test_cluster_requirements');
        $client = $this->nativeClient($redis);
        $this->assertNull(RedisRequirements::connectionError($redis, hashFieldExpiration: true, indexed: true));
        $this->assertSame($client, $this->nativeClient($redis));
    }

    public function testSameSlotCallbackTransactionKeepsPoolReusable(): void
    {
        $redis = $this->maxOneRedisConnection('test_cluster_same_slot_transaction');
        $firstKey = '{cluster-transaction}:first';
        $secondKey = '{cluster-transaction}:second';
        $native = $this->nativeClient($redis);

        $result = $redis->transaction(static function (RedisCluster $transaction) use ($firstKey, $secondKey): void {
            $transaction->set($firstKey, 'first');
            $transaction->set($secondKey, 'second');
        });

        $this->assertSame([true, true], $result);
        $this->assertSame($native, $this->nativeClient($redis));
        $this->assertSame('first', $redis->get($firstKey));
        $this->assertSame('second', $redis->get($secondKey));
    }

    public function testSubscriberDiscoveryKeepsThePinnedConnectionAndItsRawMode(): void
    {
        $name = $this->createRedisConnectionWithOptions('test_cluster_pinned_subscriber', ['prefix' => ''], maxConnections: 1);
        $connections = config()->array('database.redis');
        $connections[$name]['pool']['wait_timeout'] = 0.05;
        config(['database.redis' => $connections]);
        $redis = Redis::connection($name);
        $pool = $this->app->make(PoolManager::class)->pool($name);

        $redis->withPinnedConnection(function () use ($redis, $pool): void {
            $redis->withConnection(function (RedisConnection $connection) use ($redis, $pool): void {
                $this->assertSame(1, $pool->getBorrowedCount());
                $subscriber = $redis->subscriber();

                try {
                    $this->assertSame(1, $pool->getBorrowedCount());
                    $this->assertFalse($connection->getShouldTransform());
                    $this->assertSame($connection, $redis->withConnection(
                        fn (RedisConnection $held): RedisConnection => $held,
                        transform: false,
                    ));
                    $this->assertTrue($connection->set('subscriber:owned', 'usable'));
                } finally {
                    $subscriber->close();
                }
            }, transform: false);
        });

        $this->assertSame(0, $pool->getBorrowedCount());
    }

    public function testRefusedTransactionDoesNotShiftLaterRepliesOnTheSameClient(): void
    {
        $redis = $this->maxOneRedisConnection('test_cluster_refused_transaction');
        $key = '{transaction}:marker';
        $redis->set($key, 'expected');

        $redis->withConnection(function (RedisConnection $connection) use ($key): void {
            $transaction = $connection->multi();
            $transaction->get($key);

            try {
                // Route a missing-argument command to the same slot without changing server settings.
                $transaction->rawCommand($key, 'GET');
                $this->fail('Expected Redis to refuse the command.');
            } catch (RedisClusterException $exception) {
                $this->assertStringContainsString('wrong number of arguments', $transaction->getLastError());
            }

            try {
                $transaction->exec();
                $this->fail('Expected the refused command to abort the transaction.');
            } catch (RedisClusterException $exception) {
                $this->assertStringContainsString('EXEC', $exception->getMessage());
            }

            $this->assertSame('expected', $transaction->get($key));
        });
    }

    public function testCrossSlotTransactionFailureReconnectsBeforePoolReuse(): void
    {
        $redis = $this->maxOneRedisConnection('test_cluster_failed_transaction');
        [$firstKey, $secondKey] = $this->sameMasterDifferentSlotKeys($this->nativeClient($redis));
        $redis->set($firstKey, 'first-before');
        $redis->set($secondKey, 'second-before');
        $failedClient = $this->nativeClient($redis);

        try {
            $redis->transaction(static function (RedisCluster $transaction) use ($firstKey, $secondKey): void {
                $transaction->set($firstKey, 'first-after');
                $transaction->set($secondKey, 'second-after');
            });
            $this->fail('Expected the cross-slot transaction to fail.');
        } catch (RedisClusterException $exception) {
            $this->assertStringContainsString('Error processing EXEC across the cluster', $exception->getMessage());
        }

        $replacementClient = $this->nativeClient($redis);

        $this->assertNotSame($failedClient, $replacementClient);
        $this->assertSame('first-before', $redis->get($firstKey));
        $this->assertSame('second-before', $redis->get($secondKey));
    }

    public function testPinnedConnectionRecoversAfterCaughtCrossSlotTransactionFailure(): void
    {
        $redis = $this->maxOneRedisConnection('test_cluster_pinned_failed_transaction');
        [$firstKey, $secondKey] = $this->sameMasterDifferentSlotKeys($this->nativeClient($redis));
        $redis->set($firstKey, 'first-before');
        $redis->set($secondKey, 'second-before');
        $replacementClient = null;

        $redis->withPinnedConnection(function () use ($redis, $firstKey, $secondKey, &$replacementClient): void {
            $failedClient = $this->nativeClient($redis);

            try {
                $redis->transaction(static function (RedisCluster $transaction) use ($firstKey, $secondKey): void {
                    $transaction->set($firstKey, 'first-after');
                    $transaction->set($secondKey, 'second-after');
                });
                $this->fail('Expected the cross-slot transaction to fail.');
            } catch (RedisClusterException $exception) {
                $this->assertStringContainsString('Error processing EXEC across the cluster', $exception->getMessage());
            }

            $replacementClient = $this->nativeClient($redis);

            $this->assertNotSame($failedClient, $replacementClient);
            $this->assertSame('first-before', $redis->get($firstKey));
            $this->assertSame('second-before', $redis->get($secondKey));
        });

        $this->assertSame($replacementClient, $this->nativeClient($redis));
    }

    public function testAbandonedMultiDiscardsNativeClient(): void
    {
        $redis = $this->maxOneRedisConnection('test_cluster_abandoned_multi');
        $abandoned = $redis->multi();

        $redis->releaseContextConnection();

        $replacement = $this->nativeClient($redis);

        $this->assertNotSame($abandoned, $replacement);
        $this->assertSame(PhpRedis::ATOMIC, $replacement->getMode());
        $this->assertTrue($redis->set('{cluster-after-multi}:key', 'healthy'));
        $this->assertSame('healthy', $redis->get('{cluster-after-multi}:key'));
    }

    public function testWatchAndSameSlotTransactionSucceedOnOneNativeClient(): void
    {
        $redis = $this->maxOneRedisConnection('test_cluster_watch_transaction');
        $key = '{cluster-watch}:key';
        $redis->set($key, 'before');

        $this->assertTrue($redis->watch($key));
        $watchedClient = $this->nativeClient($redis);
        $result = $redis->transaction(function (RedisCluster $transaction) use ($key, $watchedClient): void {
            $this->assertSame($watchedClient, $transaction);
            $transaction->get($key);
            $transaction->set($key, 'after');
        });

        $this->assertSame(['before', true], $result);

        $redis->releaseContextConnection();

        $this->assertSame($watchedClient, $this->nativeClient($redis));
        $this->assertSame('after', $redis->get($key));
    }

    public function testWatchConflictPinsCurrentPhpRedisClusterResultShape(): void
    {
        $redis = $this->maxOneRedisConnection('test_cluster_watch_conflict');
        $other = $this->maxOneRedisConnection('test_cluster_watch_conflict_other');
        $key = '{cluster-watch-conflict}:key';
        $redis->set($key, 'before');

        $this->assertTrue($redis->watch($key));
        $watchedClient = $this->nativeClient($redis);
        $other->set($key, 'changed');
        $result = $redis->transaction(static function (RedisCluster $transaction) use ($key): void {
            $transaction->set($key, 'after');
        });

        // PhpRedis currently returns one false result per queued command instead of false for a Cluster WATCH conflict.
        $this->assertSame([false], $result);

        $redis->releaseContextConnection();

        $this->assertSame($watchedClient, $this->nativeClient($redis));
        $this->assertSame('changed', $redis->get($key));
    }

    public function testSortedSetIntersectionAndUnionReturnDistinctResults(): void
    {
        $redis = $this->redisClient();
        $keys = ['{scores}:first', '{scores}:second'];
        $redis->zadd($keys[0], 1, 'shared', 3, 'first');
        $redis->zadd($keys[1], 1, 'shared', 4, 'second');

        $this->assertSame(['shared'], $redis->zinter($keys));
        $this->assertSame(['shared', 'first', 'second'], $redis->zunion($keys));
    }

    public function testHashSetAndSortedSetScansUseNativeClusterSignatures(): void
    {
        $redis = Redis::connection($this->createRedisConnectionWithOptions(
            'test_cluster_data_structure_scans',
            ['prefix' => 'cluster:', 'scan_prefix' => true],
        ));
        $hashKey = '{cluster-scans}:hash';
        $setKey = '{cluster-scans}:set';
        $sortedSetKey = '{cluster-scans}:sorted-set';

        $redis->hset($hashKey, 'field:1', 'one', 'field:2', 'two');
        $redis->sadd($setKey, 'member:1', 'member:2');
        $redis->zadd($sortedSetKey, 1.0, 'sorted:1', 2.0, 'sorted:2');

        $cursor = null;
        $hash = [];
        while (($chunk = $redis->hscan($hashKey, $cursor)) !== false) {
            [$cursor, $fields] = $chunk;
            $hash = array_merge($hash, $fields);
        }
        ksort($hash);

        $cursor = null;
        $set = [];
        while (($chunk = $redis->sscan($setKey, $cursor, '*')) !== false) {
            [$cursor, $members] = $chunk;
            $set = array_merge($set, $members);
        }
        sort($set);

        $cursor = null;
        $sortedSet = [];
        while (($chunk = $redis->zscan($sortedSetKey, $cursor, '*')) !== false) {
            [$cursor, $members] = $chunk;
            $sortedSet = array_merge($sortedSet, $members);
        }
        ksort($sortedSet);

        $this->assertSame(['field:1' => 'one', 'field:2' => 'two'], $hash);
        $this->assertSame(['member:1', 'member:2'], $set);
        $this->assertSame(['sorted:1' => 1.0, 'sorted:2' => 2.0], $sortedSet);
    }

    public function testScanVisitsEveryMasterAndTerminatesOnFalse(): void
    {
        $redis = $this->maxOneRedisConnection('test_cluster_scan');
        $expected = ['cluster-scan:{a}', 'cluster-scan:{b}', 'cluster-scan:{c}'];

        foreach ($expected as $key) {
            $redis->set($key, 'value');
        }

        // Different slots can share a master; verify this test exercises multiple masters.
        $client = $this->nativeClient($redis);
        $mastersWithKeys = 0;

        foreach ($client->_masters() as $master) {
            $cursor = null;

            do {
                if ($client->scan($cursor, $master, 'cluster-scan:*', 10)) {
                    ++$mastersWithKeys;
                    break;
                }
            } while ($cursor !== 0);
        }

        $this->assertGreaterThan(1, $mastersWithKeys);

        $cursor = null;
        $keys = [];
        $iterations = 0;

        while (($page = $redis->scan($cursor, 'cluster-scan:*', 1)) !== false) {
            $this->assertLessThan(100, ++$iterations, 'The completed scan must not restart.');
            [$cursor, $batch] = $page;
            array_push($keys, ...$batch);
        }

        $this->assertEqualsCanonicalizing($expected, array_unique($keys));
    }

    private function maxOneRedisConnection(string $name): RedisProxy
    {
        return Redis::connection($this->createRedisConnectionWithOptions(
            $name,
            ['prefix' => ''],
            maxConnections: 1,
        ));
    }

    private function nativeClient(RedisProxy $redis): RedisCluster
    {
        return $redis->withConnection(function (RedisConnection $connection): RedisCluster {
            $client = $connection->client();

            $this->assertInstanceOf(RedisCluster::class, $client);

            return $client;
        });
    }

    /**
     * Find keys from different slots served by the same live master.
     *
     * @return array{string, string}
     */
    private function sameMasterDifferentSlotKeys(RedisCluster $client): array
    {
        $masters = $client->_masters();
        $this->assertNotEmpty($masters);

        $slotRanges = $client->rawCommand($masters[0], 'CLUSTER', 'SLOTS');
        $this->assertIsArray($slotRanges);

        $candidateByRange = [];

        for ($index = 0; $index < 64; ++$index) {
            $key = "{cluster-transaction-{$index}}:key";
            $slot = $client->rawCommand($masters[0], 'CLUSTER', 'KEYSLOT', $key);
            $this->assertIsInt($slot);

            foreach ($slotRanges as $rangeIndex => $slotRange) {
                if ($slot < $slotRange[0] || $slot > $slotRange[1]) {
                    continue;
                }

                if (isset($candidateByRange[$rangeIndex]) && $candidateByRange[$rangeIndex][1] !== $slot) {
                    return [$candidateByRange[$rangeIndex][0], $key];
                }

                $candidateByRange[$rangeIndex] = [$key, $slot];

                break;
            }
        }

        $this->fail('Unable to find two different slots served by one Redis Cluster master.');
    }
}
