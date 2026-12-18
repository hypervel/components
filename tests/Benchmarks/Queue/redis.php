#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Horizon\Events\JobDeleted;
use Hypervel\Horizon\Events\JobsMigrated;
use Hypervel\Horizon\Listeners\MarkJobsAsMigrated;
use Hypervel\Horizon\Listeners\UpdateJobMetrics;
use Hypervel\Horizon\RedisQueue as HorizonQueue;
use Hypervel\Horizon\Repositories\RedisJobRepository;
use Hypervel\Horizon\Repositories\RedisMetricsRepository;
use Hypervel\Horizon\Stopwatch;
use Hypervel\Queue\Jobs\RedisJob;
use Hypervel\Queue\RedisQueue;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\MicroBenchmark;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

$socket = getenv('QUEUE_BENCHMARK_REDIS_SOCKET') ?: throw new RuntimeException('Set QUEUE_BENCHMARK_REDIS_SOCKET to a disposable Redis socket.');

Bootstrapper::bootstrap();
$app = Application::create(options: ['load_environment_variables' => false]);
$redis = null;

try {
    $connection = [
        'host' => $socket,
        'port' => 0,
        'database' => 0,
        'pool' => ['max_connections' => 1, 'heartbeat_interval' => null],
    ];
    $app->make('config')->set('database.redis.benchmark', $connection);
    $app->make('config')->set('database.redis.horizon', $connection);
    $redis = $app->make(RedisFactory::class);

    $listener = new MarkJobsAsMigrated(new RedisJobRepository($redis));
    $app->make(Dispatcher::class)->listen(JobsMigrated::class, $listener->handle(...));
    $scenarios = [];

    foreach (['empty' => 60, 'ready' => 60, 'no-retry' => null, 'expired' => 0, 'horizon-empty' => 60, 'horizon-ready' => 60] as $case => $retryAfter) {
        $name = 'bench-' . bin2hex(random_bytes(8));
        $class = str_starts_with($case, 'horizon-') ? HorizonQueue::class : RedisQueue::class;
        $queue = new $class($redis, $name, 'benchmark', $retryAfter);
        $queue->setContainer($app)->setConnectionName('redis');
        $ready = str_ends_with($case, 'ready');

        $scenarios[$case] = static function (int $operations) use ($queue, $name, $ready, $case): void {
            static $seeded = false;

            if (! $seeded) {
                if ($ready) {
                    $queue->getConnection()->eval(<<<'LUA'
for i = 1, 4096 do
    redis.call('rpush', KEYS[1], '{"id":"' .. i .. '","job":"Example","data":{},"attempts":0}')
    redis.call('rpush', KEYS[2], 1)
end
LUA, 2, "queues:{$name}", "queues:{$name}:notify");
                } elseif ($case === 'expired') {
                    $queue->pushRaw('{"id":"retry","job":"Example","data":{},"attempts":0}');
                }

                $seeded = true;
            }

            for ($index = 0; $index < $operations; ++$index) {
                $job = $queue->pop();
            }

            if (($job !== null) !== ($ready || $case === 'expired')) {
                throw new RuntimeException("Unexpected job count for {$case}. Check the sample size.");
            }
        };
    }

    $name = 'bench-' . bin2hex(random_bytes(8));
    $payload = json_encode(['id' => $name, 'displayName' => $name], JSON_THROW_ON_ERROR);
    $job = new RedisJob($app, new HorizonQueue($redis), $payload, $payload, 'redis', $name, 1);
    $event = new JobDeleted($job, $payload);
    $metrics = new RedisMetricsRepository($redis);
    $watch = new Stopwatch;
    $update = new UpdateJobMetrics($metrics, $watch);

    $scenarios['horizon-metrics'] = static function (int $operations) use ($update, $event, $watch, $metrics, $name): void {
        static $completed = 0;

        for ($index = 0; $index < $operations; ++$index) {
            $watch->start($name);
            $update->handle($event);
        }

        $completed += $operations;

        if ($metrics->throughputForJob($name) !== $completed || $metrics->throughputForQueue($name) !== $completed) {
            throw new RuntimeException('Unexpected Horizon job or queue throughput.');
        }
    };

    MicroBenchmark::run($scenarios);
} finally {
    try {
        $redis?->purge('benchmark');
        $redis?->purge('horizon');
        $app->terminate();
    } finally {
        HandleExceptions::release($app);
    }
}
