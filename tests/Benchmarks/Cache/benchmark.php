#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\DatabaseStore;
use Hypervel\Cache\RedisStore;
use Hypervel\Cache\Repository;
use Hypervel\Cache\SerializableClassPolicy;
use Hypervel\Cache\SwooleStore;
use Hypervel\Cache\SwooleTableManager;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\MicroBenchmark;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

Bootstrapper::bootstrap();
$app = Application::create(options: ['load_environment_variables' => false]);
$state = null;
$redis = null;

try {
    $state = (new SwooleTableManager($app))->createState(1024, 256, 0.2, 12345);
    $config = $app->make('config');
    $config->set('database.connections.benchmark', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'pool' => ['testing_enabled' => true, 'max_connections' => 1, 'heartbeat_interval' => null],
    ]);

    $policy = new SerializableClassPolicy(static fn (): false => false);
    $policy->finalize();

    $stores = [
        'array' => new ArrayStore,
        'worker' => new WorkerArrayStore,
        'swoole' => new SwooleStore($state, 0.05, SwooleStore::EVICTION_POLICY_NOEVICTION, 0.05),
        'swoole-lru' => new SwooleStore($state, 0.05, SwooleStore::EVICTION_POLICY_LRU, 0.05, $policy),
        'database' => new DatabaseStore($app->make(ConnectionResolverInterface::class), 'benchmark', 'cache', 'bench:'),
    ];

    if ($socket = getenv('CACHE_BENCHMARK_REDIS_SOCKET')) {
        $prefix = 'bench:' . bin2hex(random_bytes(8)) . ':';

        foreach (['redis' => Redis::SERIALIZER_NONE, 'native' => Redis::SERIALIZER_PHP] as $name => $serializer) {
            $config->set("database.redis.{$name}", [
                'host' => $socket,
                'port' => 0,
                'database' => 0,
                'options' => ['serializer' => $serializer],
                'pool' => ['max_connections' => 1, 'heartbeat_interval' => null],
            ]);
        }

        $redis = $app->make(RedisFactory::class);
        $stores['redis'] = new RedisStore($redis, $prefix . 'php:', 'redis');
        $stores['native'] = new RedisStore($redis, $prefix . 'client:', 'native');
    }

    $values = [];

    for ($index = 0; $index < 100; ++$index) {
        $values["item-{$index}"] = "value-{$index}";
    }

    $scenarios = [];
    $ready = [];

    foreach ($stores as $name => $store) {
        $cache = new Repository($store);

        foreach ([1, 10, 100] as $count) {
            $expected = array_slice($values, 0, $count);
            $keys = array_keys($expected);

            $scenarios["{$name}-{$count}"] = static function (int $operations) use ($name, $cache, $keys, $values, $expected, &$ready): void {
                // Populate coroutine-local stores in the same coroutine as the timed reads.
                if (! isset($ready[$name])) {
                    $store = $cache->getStore();

                    if ($store instanceof DatabaseStore) {
                        $store->getConnection()->statement('create table cache (key text primary key, value text, expiration integer)');
                    }

                    $cache->putMany($values, 300);
                    $ready[$name] = true;
                }

                for ($index = 0; $index < $operations; ++$index) {
                    $result = $cache->many($keys);
                }

                if ($result !== $expected) {
                    throw new RuntimeException("Unexpected {$name} cache values.");
                }
            };
        }
    }

    MicroBenchmark::run($scenarios);
} finally {
    try {
        $state?->table()->destroy();
        $redis?->purge('redis');
        $redis?->purge('native');
        $app->make(PoolManager::class)->purgeAll();
        $app->terminate();
    } finally {
        HandleExceptions::release($app);
    }
}
