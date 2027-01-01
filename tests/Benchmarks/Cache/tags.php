#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Cache\RedisStore;
use Hypervel\Cache\Repository;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\MicroBenchmark;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

$socket = getenv('CACHE_BENCHMARK_REDIS_SOCKET');
$seeds = getenv('CACHE_BENCHMARK_CLUSTER_SEEDS');
if ($socket && $seeds) {
    throw new InvalidArgumentException('Supply either a Redis socket or Cluster seeds.');
}

Bootstrapper::bootstrap();
$app = Application::create(options: ['load_environment_variables' => false]);
$redis = null;
$stores = [];
try {
    if ($socket || $seeds) {
        $endpoint = $socket
            ? ['host' => $socket, 'port' => 0, 'database' => 0]
            : ['cluster' => ['enabled' => true, 'seeds' => explode(',', $seeds)]];
        $app->make('config')->set('database.redis.benchmark', $endpoint + [
            'pool' => ['max_connections' => 1, 'heartbeat_interval' => null],
            'options' => ['prefix' => ''],
        ]);
        $redis = $app->make(RedisFactory::class);
        $prefix = 'bench:' . bin2hex(random_bytes(8)) . ':';
        $stores['plain'] = new RedisStore($redis, $prefix . 'plain:', 'benchmark');
        $stores['indexed'] = new RedisStore($redis, $prefix . 'indexed:', 'benchmark', tags: true);
        if ($seeds) {
            $stores['pinned'] = new RedisStore($redis, $prefix . '{pinned}:', 'benchmark', tags: true);
        }
    } else {
        $stores['worker'] = new WorkerArrayStore;
    }

    $size = getenv('CACHE_BENCHMARK_INVALIDATE');
    if ($size !== false) {
        $count = filter_var($size, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($count === false) {
            throw new InvalidArgumentException('Supply a positive entry count for CACHE_BENCHMARK_INVALIDATE.');
        }

        MicroBenchmark::runInCoroutine(static function () use ($stores, $count): void {
            foreach ($stores as $name => $store) {
                if (! $store->supportsTags()) {
                    continue;
                }
                $cache = new Repository($store);
                $cache->put('warm', 'value', null, tags: ['warm']);
                $cache->invalidateTags(['warm']);
                for ($sample = 1; $sample <= 5; ++$sample) {
                    for ($start = 0; $start < $count; $start += 1000) {
                        $cache->putMany(array_fill($start, min(1000, $count - $start), 'value'), null, tags: ['group']);
                    }
                    if ($cache->get('0') !== 'value' || $cache->get((string) ($count - 1)) !== 'value') {
                        throw new RuntimeException('Missing entries before invalidation.');
                    }

                    $started = hrtime(true);
                    $cache->invalidateTags(['group']);
                    $elapsed = hrtime(true) - $started;

                    for ($start = 0; $start < $count; $start += 1000) {
                        $keys = array_map(strval(...), range($start, min($count - 1, $start + 999)));
                        if ($cache->getMany($keys) !== array_fill_keys($keys, null)) {
                            throw new RuntimeException('Invalidation left live entries.');
                        }
                    }
                    printf("%s,%d,%d,%.3f\n", $name, $count, $sample, $elapsed / 1e6);
                }
            }
        });
    } else {
        $scenarios = [];
        foreach ($stores as $name => $store) {
            $cache = new Repository($store);
            foreach ($store->supportsTags() ? [0, 1, 3, 10] : [0] as $count) {
                $tags = $count === 0 ? null : array_map(static fn (int $index): string => "group:{$index}", range(1, $count));
                $case = "{$name}-{$count}";
                $values = [];
                for ($index = 0; $index < 100; ++$index) {
                    $values["{$case}:{$index}"] = "value:{$index}";
                }
                $keys = array_keys($values);
                $key = $keys[0];
                $scenarios["{$case}-get"] = static function (int $operations) use ($cache, $key, $tags): void {
                    static $ready = false;
                    if (! $ready) {
                        $cache->put($key, 'value:0', 3600, tags: $tags);
                        $ready = true;
                    }
                    for ($index = 0; $index < $operations; ++$index) {
                        $value = $cache->get($key);
                    }
                    if ($value !== 'value:0') {
                        throw new RuntimeException('Unexpected hit value.');
                    }
                };
                $scenarios["{$case}-getMany"] = static function (int $operations) use ($cache, $keys, $values, $tags): void {
                    static $ready = false;
                    if (! $ready) {
                        $cache->putMany($values, 3600, tags: $tags);
                        $ready = true;
                    }
                    for ($index = 0; $index < $operations; ++$index) {
                        $result = $cache->getMany($keys);
                    }
                    if ($result !== $values) {
                        throw new RuntimeException('Unexpected batch values or order.');
                    }
                };
                $scenarios["{$case}-put"] = static function (int $operations) use ($cache, $key, $tags): void {
                    for ($index = 0; $index < $operations; ++$index) {
                        $cache->put($key, 'value:0', 3600, tags: $tags);
                    }
                };
                $scenarios["{$case}-putMany"] = static function (int $operations) use ($cache, $values, $tags): void {
                    for ($index = 0; $index < $operations; ++$index) {
                        $cache->putMany($values, 3600, tags: $tags);
                    }
                };
                $counter = "{$case}:counter";
                $scenarios["{$case}-increment"] = static function (int $operations) use ($cache, $counter, $tags): void {
                    static $expected = 0;
                    for ($index = 0; $index < $operations; ++$index) {
                        $value = $cache->increment($counter, tags: $tags);
                    }
                    $expected += $operations;
                    if ($value !== $expected) {
                        throw new RuntimeException('Lost a counter update.');
                    }
                };
                $scenarios["{$case}-touch"] = static function (int $operations) use ($cache, $key, $tags): void {
                    static $ready = false;
                    if (! $ready) {
                        $cache->put($key, 'value:0', 3600, tags: $tags);
                        $ready = true;
                    }
                    for ($index = 0; $index < $operations; ++$index) {
                        $touched = $cache->touch($key, 3600);
                    }
                    if (! $touched) {
                        throw new RuntimeException('Touch lost its entry.');
                    }
                };
            }
        }

        MicroBenchmark::run($scenarios);
    }
} finally {
    try {
        MicroBenchmark::runInCoroutine(static function () use ($stores): void {
            foreach ($stores as $store) {
                $store->flush();
            }
        });
    } finally {
        $redis?->purge('benchmark');
        $app->terminate();
        HandleExceptions::release($app);
    }
}
