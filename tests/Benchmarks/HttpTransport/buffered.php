<?php

declare(strict_types=1);

use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Http\Client\ConnectionException;
use Hypervel\Http\Client\Factory;
use Hypervel\Http\Client\HttpTransport;
use Hypervel\Http\Client\PendingRequest;
use Hypervel\Http\Client\Response;
use Hypervel\Inertia\InertiaServiceProvider;
use Hypervel\Inertia\Ssr\HttpGateway;
use Hypervel\Sentry\SentryServiceProvider;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;

use function Hypervel\Coroutine\parallel;
use function Hypervel\Coroutine\run;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require __DIR__ . '/Fixtures/metrics.php';

$options = getopt('', ['endpoint:', 'alternate:', 'ca:', 'requests:', 'concurrency:', 'samples:', 'bytes:', 'delay:', 'copies:', 'ssr', 'swoole', 'sentry', 'truncated', 'check']);
$endpoint = $options['endpoint'];
$endpoints = isset($options['alternate']) ? [$endpoint, $options['alternate']] : [$endpoint];
$sentry = isset($options['sentry']);
$native = isset($options['swoole']);
$ssr = isset($options['ssr']);
$truncated = isset($options['truncated']);
$message = str_repeat('x', (int) ($options['bytes'] ?? 256));
$copies = (int) ($options['copies'] ?? 1);
$page = [
    'component' => 'Dashboard', 'url' => '/', 'version' => 'benchmark',
    'props' => ['message' => $message, 'copies' => $copies, 'delay' => (int) ($options['delay'] ?? 0)],
];
$concurrency = (int) ($options['concurrency'] ?? 8);
$requests = (int) ($options['requests'] ?? 256);
$samples = (int) ($options['samples'] ?? 1);
if (min($requests, $concurrency, $samples) < 1) {
    throw new InvalidArgumentException('Requests, concurrency and samples must be positive.');
}

Bootstrapper::bootstrap();
$app = Application::create(options: [
    'load_environment_variables' => false,
    'extra' => [
        'providers' => $sentry ? [InertiaServiceProvider::class, SentryServiceProvider::class] : [InertiaServiceProvider::class],
        'env' => $sentry ? ['SENTRY_HYPERVEL_DSN=http://public@127.0.0.1:1/1'] : [],
    ],
]);
$app->make('config')->set([
    'inertia.ssr.enabled' => true,
    'inertia.ssr.ensure_bundle_exists' => false,
    'inertia.ssr.url' => $endpoint,
]);
$factory = $app->make(Factory::class);
$factory->registerConnection('benchmark');
$gateway = $app->make(HttpGateway::class);
$seen = [];
$reports = [];
$digest = null;
$failure = null;

$configure = static function (PendingRequest $request) use ($native, $options): void {
    if ($native) {
        $request->transport(HttpTransport::Swoole);
    }
    $request->withOptions(['verify' => $options['ca'] ?? true, 'proxy' => '']);
};

$send = static function (int $index) use ($gateway, $factory, $ssr, $native, $truncated, $page, $configure, $endpoints, $sentry, $message, $copies, &$digest): ?string {
    if ($ssr) {
        $gateway->configureRequestUsing(static function (PendingRequest $request) use ($configure, &$response): void {
            $configure($request);
            $request->afterResponse(static function (Response $result) use (&$response): void {
                $response = $result;
            });
        });
        $rendered = $gateway->dispatch($page) ?? throw new RuntimeException('SSR failed.');
        $body = $rendered->body;
        if (! str_contains($body, '<main>' . $message . '</main>')) {
            throw new RuntimeException('The page was not rendered.');
        }
    } else {
        $request = $factory->connection('benchmark');
        $configure($request);
        $url = $endpoints[$index % count($endpoints)];
        try {
            $response = $request->post($url . ($truncated ? '/truncated' : '/echo'), $page);
        } catch (ConnectionException $exception) {
            if (! $truncated) {
                throw $exception;
            }

            return null;
        }
        $body = $response->body();
        if ($truncated || $body !== str_repeat($message, $copies)) {
            throw new RuntimeException('Unexpected response body.');
        }
    }

    $digest ??= hash('xxh128', $body);
    if (($response->handlerStats()['transport'] ?? 'curl') !== ($native ? 'swoole' : 'curl')) {
        throw new RuntimeException('Unexpected HTTP transport.');
    }
    $identity = $response->header('X-Benchmark-Connection');
    if (! $identity || $response->header('X-Benchmark-Traced') !== ($sentry ? 'yes' : 'no')) {
        throw new RuntimeException('Missing connection identity or incorrect trace propagation.');
    }

    return $identity;
};

try {
    run(static function () use ($send, $requests, $concurrency, $samples, $options, &$seen, &$reports, &$failure): void {
        try {
            if (isset($options['check'])) {
                $send(0);

                return;
            }

            for ($sample = 0; $sample <= $samples; ++$sample) {
                $count = $sample === 0 ? $concurrency : $requests;
                $latencies = $connections = [];
                $previous = count($seen);
                gc_collect_cycles();
                memory_reset_peak_usage();
                $before = resources();
                $cpu = getrusage();
                $gc = gc_status();
                $started = hrtime(true);
                $index = 0;
                $task = static function () use ($send, &$index, &$latencies, &$connections, &$seen): void {
                    $start = hrtime(true);
                    $identity = $send($index++);
                    $latencies[] = (hrtime(true) - $start) / 1e6;
                    if ($identity !== null) {
                        $connections[$identity] = $seen[$identity] = true;
                    }
                };
                while ($index < $count) {
                    parallel(array_fill(0, min($concurrency, $count - $index), $task));
                }
                $elapsed = hrtime(true) - $started;
                $end = getrusage();
                $reports[] = [
                    'requests_per_second' => 1e9 * $count / $elapsed,
                    'cpu_us' => (
                        ($end['ru_utime.tv_sec'] + $end['ru_stime.tv_sec'] - $cpu['ru_utime.tv_sec'] - $cpu['ru_stime.tv_sec']) * 1e6
                        + $end['ru_utime.tv_usec'] + $end['ru_stime.tv_usec'] - $cpu['ru_utime.tv_usec'] - $cpu['ru_stime.tv_usec']
                    ) / $count,
                    'request_ms' => percentiles($latencies),
                    'connections' => count($connections),
                    'new_connections' => count($seen) - $previous,
                    'before' => $before,
                    'after' => resources(),
                    'peak_heap' => memory_get_peak_usage(),
                    'gc_runs' => gc_status()['runs'] - $gc['runs'],
                ];
            }
        } catch (Throwable $exception) {
            $failure = $exception;
        }
    }, SWOOLE_HOOK_ALL);

    $factory->forgetConnectionHandlers();
    gc_collect_cycles();
    if ($failure !== null) {
        throw $failure;
    }

    echo json_encode(['digest' => $digest, 'samples' => $reports, 'cleanup' => resources()], JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    $app->terminate();
    HandleExceptions::release($app);
}
