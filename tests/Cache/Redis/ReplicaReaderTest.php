<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Redis;

use Hypervel\Cache\CacheManager;
use Hypervel\Cache\RedisStore;
use Hypervel\Queue\RedisQueue;
use Hypervel\Redis\ClusterReadRouting;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;

class ReplicaReaderTest extends RedisCacheTestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testIndexedReadsUseTheReaderForBothCommands(bool $cluster): void
    {
        $primary = $cluster
            ? ['cluster' => ['enabled' => true, 'seeds' => ['node:7000']]]
            : ['host' => 'writer', 'port' => 6379];
        $replica = $cluster
            ? $primary + ['options' => ['read_routing' => 'primary_and_replicas']]
            : ['host' => 'reader', 'port' => 6379];

        config([
            'database.redis' => ['options' => ['prefix' => '{app}:'], 'writer' => $primary, 'reader' => $replica],
            'cache.stores.catalog' => [
                'driver' => 'redis', 'prefix' => 'catalog:', 'connection' => 'writer',
                'replica_connection' => 'reader', 'tags' => true,
            ],
        ]);

        $connection = $cluster ? $this->mockClusterConnection() : $this->mockConnection();
        $connection->client()->expects('get')->with('catalog:_tagged:d:item')->returns('i:1;');
        $connection->client()->expects('mget')->with(['catalog:_tagged:d:item', 'catalog:_tagged:d:0'])->returns(['i:1;', false]);
        $this->app->instance('redis', $this->createRedisFactory($connection, 'reader'));
        $reader = (new CacheManager($this->app))->replicaReader('catalog');

        $this->assertSame(1, $reader->get('item'));
        $this->assertSame(['item' => 1, 0 => 'missing'], $reader->getMany(['item', '0', 'item'], 'missing'));
    }

    #[TestWith([['host' => 'WRITER'], 'separate reader'])]
    #[TestWith([['database' => 2], 'same database'])]
    #[TestWith([['options' => ['prefix' => 'wrong:']], 'options.prefix'])]
    #[TestWith([['options' => ['serializer' => 'php']], 'options.serializer'])]
    #[TestWith([['options' => ['compression' => 'lzf']], 'options.compression'])]
    #[TestWith([['options' => ['pack_ignore_numbers' => true]], 'options.pack_ignore_numbers'])]
    #[TestWith([['cluster' => ['enabled' => true, 'seeds' => ['node:7000']]], 'Cluster mode'])]
    #[TestWith([['sentinel' => ['enabled' => true, 'nodes' => ['node:26379'], 'master_name' => 'master']], 'Sentinel'])]
    public function testRejectsMismatchedReaderBeforeConnecting(array $settings, string $message): void
    {
        config([
            'database.redis' => [
                'options' => [],
                'writer' => ['host' => 'writer', 'port' => 6379],
                'reader' => $settings + ['host' => 'reader', 'port' => 6379],
            ],
            'cache.stores.catalog' => ['driver' => 'redis', 'connection' => 'writer', 'replica_connection' => 'reader'],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        (new CacheManager($this->app))->replicaReader('catalog');
    }

    #[TestWith(['replica_on_error', 'Queues'])]
    #[TestWith(['primary_and_replicas', 'Cache'])]
    #[TestWith(['primary_and_replicas', 'Cache locking'])]
    public function testPrimaryOnlyConsumersCheckTheActiveProxyAfterPurge(string $routing, string $feature): void
    {
        config([
            'database.redis' => [
                'options' => [],
                'jobs' => ['cluster' => ['enabled' => true, 'seeds' => ['node:7000']]],
            ],
        ]);
        $redis = $this->app->make('redis');
        $store = new RedisStore($redis, connection: 'jobs', lockConnection: 'jobs');
        $this->assertSame(ClusterReadRouting::Primary, $store->connection()->readRouting);
        config(['database.redis.options.read_routing' => $routing]);
        $redis->purge('jobs');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("{$feature} requires primary reads");
        match ($feature) {
            'Queues' => (new RedisQueue($redis, connection: 'jobs'))->pendingSize(),
            'Cache' => $store->get('key'),
            'Cache locking' => $store->lock('key'),
        };
    }
}
