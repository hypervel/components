#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\CoordinatorManager;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Http\JsonResponse;
use Hypervel\HttpServer\RequestBridge;
use Hypervel\HttpServer\ResponseBridge;
use Hypervel\HttpServer\Server;
use Hypervel\Routing\Router;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\ChirpsDatabase;
use Hypervel\Tests\Benchmarks\Http\Fixtures\ChirpController;
use Hypervel\Tests\Benchmarks\Http\Fixtures\NullResponse;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use Hypervel\Tests\Benchmarks\View\Fixtures\Badge;
use Hypervel\View\View;
use Swoole\Coroutine;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Runtime;

use function Hypervel\Coroutine\run;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

Bootstrapper::bootstrap();
$databasePath = tempnam(sys_get_temp_dir(), 'hypervel-http-benchmark-');

if ($databasePath === false) {
    throw new RuntimeException('Cannot create the benchmark database.');
}

$application = null;

try {
    $application = Application::create(options: ['load_environment_variables' => false]);
    ChirpsDatabase::create($application, $databasePath);

    $plain = static fn (): array => ['ok' => true, 'id' => 1, 'name' => 'hello'];
    $router = $application->make('router');
    $router->get('/plain', $plain);
    $router->post('/plain', $plain);
    $router->get('/api/plain', $plain);
    $application->make('blade.compiler')->component('benchmark-badge', Badge::class);
    $router->get('/badges', static fn (): View => $application->make('view')->file(__DIR__ . '/Fixtures/badges.blade.php'));
    $router->middleware('api')->prefix('api')->group(static function (Router $router): void {
        $router->get('/v1/chirps', [ChirpController::class, 'index']);
        $router->get('/v1/chirps/{id}', [ChirpController::class, 'show']);
    });

    $server = new Server($application);
    $server->bootstrapForServer('http');
    CoordinatorManager::until(Constants::WORKER_START)->resume();

    // Requests are parsed from raw bytes, so the bridge reads what Swoole gives it for a real connection.
    $parse = static function (string $raw): SwooleRequest {
        $request = SwooleRequest::create();

        if ($request->parse($raw) !== strlen($raw) || ! $request->isCompleted()) {
            throw new RuntimeException('The raw request did not parse.');
        }

        return $request;
    };

    $client = "Host: localhost:8080\r\nUser-Agent: k6/0.49.0\r\nAccept: application/json\r\nAccept-Encoding: gzip\r\nConnection: keep-alive\r\n\r\n";
    $body = '{"name":"hello","tags":["a","b"],"active":true}';
    $list = array_fill(0, 100, 'an input value');
    $listBody = json_encode($list, JSON_THROW_ON_ERROR);
    $customHeaders = '';

    for ($index = 0; $index < 24; ++$index) {
        $customHeaders .= "X-Field-{$index}: content\r\n";
    }

    $plainBody = '{"ok":true,"id":1,"name":"hello"}';

    // Each request with a check of its response: a request that fails early would look like a fast one.
    $requests = [
        'request-plain' => [
            $parse("GET /plain?page=2 HTTP/1.1\r\n" . $client),
            static fn (NullResponse $response): bool => $response->content === $plainBody,
        ],
        'request-browser' => [
            $parse("GET /plain?page=2 HTTP/1.1\r\nHost: example.test\r\nConnection: keep-alive\r\nCache-Control: max-age=0\r\nsec-ch-ua: \"Chromium\";v=\"130\"\r\nsec-ch-ua-mobile: ?0\r\nsec-ch-ua-platform: \"Linux\"\r\nUpgrade-Insecure-Requests: 1\r\nUser-Agent: Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36\r\nAccept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8\r\nSec-Fetch-Site: same-origin\r\nSec-Fetch-Mode: navigate\r\nSec-Fetch-Dest: document\r\nReferer: https://example.test/home\r\nAccept-Encoding: gzip, deflate, br, zstd\r\nAccept-Language: en-US,en;q=0.9\r\nX-Forwarded-For: 203.0.113.7\r\nX-Forwarded-Proto: https\r\nCookie: XSRF-TOKEN=abcdefghijklmnopqrstuvwxyz0123456789; hypervel_session=abcdefghijklmnopqrstuvwxyz0123456789; theme=dark\r\n\r\n"),
            static fn (NullResponse $response): bool => $response->content === $plainBody,
        ],
        'request-json-post' => [
            $parse("POST /plain HTTP/1.1\r\nHost: localhost:8080\r\nUser-Agent: k6/0.49.0\r\nAccept: application/json\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nAuthorization: Bearer abcdefghijklmnopqrstuvwxyz0123456789\r\nConnection: keep-alive\r\n\r\n" . $body),
            static fn (NullResponse $response): bool => $response->content === $plainBody,
        ],
        'request-json-list' => [
            $parse("POST /plain HTTP/1.1\r\nHost: test.local\r\nContent-Type: application/json\r\nContent-Length: " . strlen($listBody) . "\r\n\r\n" . $listBody),
            static fn (NullResponse $response): bool => $response->content === $plainBody,
        ],
        'request-custom' => [
            $parse("GET /plain?page=2 HTTP/1.1\r\nHost: test.local\r\n" . $customHeaders . "\r\n"),
            static fn (NullResponse $response): bool => $response->content === $plainBody,
        ],
        'request-cors' => [
            $parse("GET /api/plain?page=2 HTTP/1.1\r\nOrigin: http://app.test\r\n" . $client),
            static fn (NullResponse $response): bool => $response->content === $plainBody
                && isset($response->headers['access-control-allow-origin']),
        ],
        'request-components' => [
            $parse("GET /badges HTTP/1.1\r\n" . $client),
            static fn (NullResponse $response): bool => $response->content === str_repeat('<span>Inbox (3)</span>', 10),
        ],
        'request-chirps-page' => [
            $parse("GET /api/v1/chirps?page=2 HTTP/1.1\r\n" . $client),
            static function (NullResponse $response): bool {
                $page = json_decode($response->content, true);

                return ($page['current_page'] ?? null) === 2
                    && count($page['data']) === 50
                    && $page['data'][0]['author']['username'] === 'author10';
            },
        ],
        'request-chirp' => [
            $parse("GET /api/v1/chirps/150 HTTP/1.1\r\n" . $client),
            static fn (NullResponse $response): bool => (json_decode($response->content, true)['author']['username'] ?? null) === 'author10',
        ],
    ];

    $response = new NullResponse;

    // Inside a coroutine Swoole runs each SQLite step on its thread pool, about 9 µs a row, which would bury
    // what the framework itself costs, so that hook is off while requests run.
    $withoutSqliteHook = static function (Closure $callback): void {
        $flags = Runtime::getHookFlags();
        Runtime::setHookFlags($flags & ~SWOOLE_HOOK_PDO_SQLITE);

        try {
            $callback();
        } finally {
            Runtime::setHookFlags($flags);
        }
    };

    $scenarios = [];

    foreach ($requests as $name => [$request]) {
        $handler = static function () use ($server, $request, $response): void {
            $server->onRequest($request, $response);
        };

        // The server handles each request in a coroutine of its own, so each one here gets one too. A request
        // that waits, as the first one does to open the database connection, is joined: requests never overlap.
        $scenarios[$name] = static function (int $operations) use ($withoutSqliteHook, $handler): void {
            $withoutSqliteHook(static function () use ($operations, $handler): void {
                for ($index = 0; $index < $operations; ++$index) {
                    $coroutine = Coroutine::create($handler);

                    if (Coroutine::exists($coroutine)) {
                        Coroutine::join([$coroutine]);
                    }
                }
            });
        };
    }

    // An exception thrown inside a coroutine ends the process before the database file is removed,
    // so a rejected response is reported once the coroutine has returned.
    $rejected = null;

    run(static function () use ($requests, $scenarios, $response, &$rejected): void {
        foreach ($requests as $name => [, $accepts]) {
            $response->status = 0;
            $response->content = '';
            $response->headers = [];
            $scenarios[$name](1);

            if ($response->status !== 200 || ! $accepts($response)) {
                $rejected = "{$name} returned {$response->status}: " . substr($response->content, 0, 300);

                return;
            }
        }

        $response->headers = null;
    });

    if ($rejected !== null) {
        throw new RuntimeException($rejected);
    }

    $parsed = RequestBridge::createFromSwoole($requests['request-json-list'][0]);

    if ($parsed->post() !== $list || $parsed->request !== $parsed->json()) {
        throw new RuntimeException('The JSON list did not populate the request bag.');
    }

    foreach (['plain', 'browser', 'json-post', 'json-list', 'custom'] as $name) {
        $request = $requests["request-{$name}"][0];
        $scenarios["bridge-{$name}"] = static function (int $operations) use ($request): void {
            for ($index = 0; $index < $operations; ++$index) {
                RequestBridge::createFromSwoole($request);
            }
        };
    }

    foreach ([0, 20] as $extraHeaders) {
        $json = new JsonResponse(['ok' => true]);

        for ($index = 0; $index < $extraHeaders; ++$index) {
            $json->headers->set("X-Field-{$index}", 'value');
        }

        $scenarios["response-{$extraHeaders}"] = static function (int $operations) use ($json, $response): void {
            for ($index = 0; $index < $operations; ++$index) {
                ResponseBridge::send($json, $response, 'HTTP/1.1');
            }
        };
    }

    MicroBenchmark::run($scenarios);
} finally {
    try {
        $application?->make(PoolManager::class)->purgeAll();
        $application?->terminate();
    } finally {
        unlink($databasePath);
    }
}
