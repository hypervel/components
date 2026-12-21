#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Cache\Events\CacheHit;
use Hypervel\Cache\Events\RetrievingKey;
use Hypervel\Context\RequestContext;
use Hypervel\Cookie\CookieValuePrefix;
use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\CoordinatorManager;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\HttpServer\RequestBridge;
use Hypervel\HttpServer\ResponseBridge;
use Hypervel\HttpServer\Server;
use Hypervel\OpenTelemetry\Instrumentation\RuntimeInstrumentation;
use Hypervel\OpenTelemetry\OpenTelemetryManager;
use Hypervel\OpenTelemetry\OpenTelemetryServiceProvider;
use Hypervel\OpenTelemetry\Support\ProcessIdentity;
use Hypervel\Routing\Router;
use Hypervel\Sentry\Features\CacheIntegration;
use Hypervel\Sentry\Http\HypervelRequestFetcher;
use Hypervel\Sentry\SentryServiceProvider;
use Hypervel\Telescope\TelescopeServiceProvider;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\Chirp;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\ChirpResource;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\ChirpsDatabase;
use Hypervel\Tests\Benchmarks\Http\Fixtures\ChirpController;
use Hypervel\Tests\Benchmarks\Http\Fixtures\NullResponse;
use Hypervel\Tests\Benchmarks\Http\Fixtures\TelemetryExporters;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use Hypervel\Tests\Benchmarks\View\Fixtures\Badge;
use Hypervel\View\View;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Swoole\Coroutine;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Runtime;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

Bootstrapper::bootstrap();
$databasePath = tempnam(sys_get_temp_dir(), 'hypervel-http-benchmark-');

if ($databasePath === false) {
    throw new RuntimeException('Cannot create the benchmark database.');
}

$application = null;
$telemetry = null;

try {
    $application = Application::create(options: ['load_environment_variables' => false]);
    ChirpsDatabase::create($application, $databasePath);
    $mode = getenv('BENCHMARK_OTEL');

    if ($mode !== false) {
        $config = $application->make('config');
        $config->set('opentelemetry.enabled', $mode !== 'disabled');
        $application->register(OpenTelemetryServiceProvider::class);
        $runtime = 'opentelemetry.instrumentation.' . RuntimeInstrumentation::class . '.metrics';
        $config->set([
            'opentelemetry.traces.sampler' => $mode === 'unsampled' ? 'always_off' : 'parentbased_always_on',
            'opentelemetry.traces.exporter' => [$mode === 'metrics' ? 'none' : 'local'],
            'opentelemetry.metrics.exporter' => [$mode === 'traces' ? 'none' : 'local'],
            'opentelemetry.logs.exporter' => ['none'],
            'opentelemetry.exporters.local' => ['driver' => 'local'],
            // There is no listening Swoole server in this process.
            $runtime => array_replace($config->array($runtime), array_fill_keys([
                'hypervel.server.connections',
                'hypervel.server.requests',
                'hypervel.server.tasks.active',
                'hypervel.server.task_queue.size',
                'hypervel.worker.requests',
            ], false)),
        ]);
        $exporters = new TelemetryExporters;
        $telemetry = $application->make(OpenTelemetryManager::class);
        $telemetry->extend('local', static fn () => $exporters);
        $telemetry->bind(ProcessIdentity::eventWorker(0));
    }

    $sentry = getenv('BENCHMARK_SENTRY');

    if ($sentry !== false) {
        $transport = new class implements TransportInterface {
            public int $transactions = 0;

            public int $spans = 0;

            public function send(Event $event): Result
            {
                if ($event->getTransaction() !== null) {
                    ++$this->transactions;
                    $this->spans += count($event->getSpans());
                }

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };
        $application->make('config')->set([
            'sentry.dsn' => 'https://publickey@localhost.invalid/123',
            'sentry.transport' => $transport,
            'sentry.traces_sample_rate' => match ($sentry) {
                'default' => null,
                'unsampled' => 0.0,
                'sampled' => 1.0,
            },
        ]);
        $application->register(SentryServiceProvider::class);
    }

    $withTelescope = getenv('BENCHMARK_TELESCOPE') === '1';

    if ($withTelescope) {
        $application->make('config')->set([
            'cache.default' => 'array',
            'telescope.enabled' => true,
            'telescope.storage.database.connection' => 'benchmark',
        ]);
        $application->register(TelescopeServiceProvider::class);
        MicroBenchmark::runInCoroutine(static function (): void {
            (require dirname(__DIR__, 3) . '/src/telescope/database/migrations/2025_02_08_000000_create_telescope_entries_table.php')->up();
        });
    }

    $application->make('config')->set(['session.driver' => 'array', 'session.lottery' => [0, 100]]);

    $plain = static fn (): array => ['ok' => true, 'id' => 1, 'name' => 'hello'];
    $router = $application->make('router');
    $router->get('/plain', $plain);
    $router->post('/plain', $plain);
    $router->get('/api/plain', $plain);
    $application->make('blade.compiler')->component('benchmark-badge', Badge::class);
    $router->get('/badges', static fn (): View => $application->make('view')->file(__DIR__ . '/Fixtures/badges.blade.php'));
    $account = __DIR__ . '/Fixtures/account.blade.php';
    $router->middleware('web')->get('/account', static fn (): View => $application->make('view')->file($account))->name('account');
    $router->middleware('api')->prefix('api')->group(static function (Router $router): void {
        $router->get('/v1/chirps', [ChirpController::class, 'index']);
        $router->get('/v1/chirps/{id}', [ChirpController::class, 'show'])->name('chirps.show');
        $router->get('/v1/resources', static fn () => JsonResource::collection(
            Chirp::query()->with('author')->orderByDesc('id')->limit(50)->get()
        ));
        $router->get('/v1/json-api', static fn () => ChirpResource::collection(
            Chirp::query()->orderByDesc('id')->limit(50)->get()
        ));
        $router->get('/v1/links', static fn (): array => array_map(
            static fn (int $id): string => route('chirps.show', $id),
            range(1, 20)
        ));
        $router->get('/v1/direct/{id}', [ChirpController::class, 'find']);
        $router->get('/v1/bound/{chirp}', [ChirpController::class, 'bound']);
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
    $isChirp = static function (NullResponse $response): bool {
        $chirp = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);

        return $chirp['id'] === 150 && $chirp['text'] === 'Chirp 150' && ! isset($chirp['author']);
    };

    $session = $application->make('session')->driver();
    $sessionName = $session->getName();
    $sessionId = str_repeat('a', 40);
    $token = str_repeat('z', 40);
    $session->setId($sessionId);
    $session->put(['_token' => $token, 'name' => 'Ada & Co']);
    $session->save();

    $encrypter = $application->make('encrypter');
    $sessionCookie = CookieValuePrefix::create($sessionName, $encrypter->getKey()) . $sessionId;
    $xsrfCookie = CookieValuePrefix::create('XSRF-TOKEN', $encrypter->getKey()) . $token;
    $cookies = $sessionName . '=' . rawurlencode($encrypter->encryptString($sessionCookie))
        . '; XSRF-TOKEN=' . rawurlencode($encrypter->encryptString($xsrfCookie));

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
        'request-web' => [
            $parse("GET /account?tab=profile HTTP/1.1\r\nHost: example.test\r\nCookie: {$cookies}\r\nAccept: text/html\r\nConnection: keep-alive\r\n\r\n"),
            static fn (NullResponse $response): bool => str_contains($response->content, 'Ada &amp; Co')
                && str_contains($response->content, 'action="http://example.test/account"')
                && str_contains($response->content, $token)
                && isset($response->cookies[$sessionName], $response->cookies['XSRF-TOKEN'])
                && $encrypter->decryptString($response->cookies[$sessionName]) === $sessionCookie
                && $encrypter->decryptString($response->cookies['XSRF-TOKEN']) === $xsrfCookie,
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
        'request-resources' => [
            $parse("GET /api/v1/resources HTTP/1.1\r\n" . $client),
            static function (NullResponse $response): bool {
                $rows = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR)['data'];

                return count($rows) === 50 && $rows[0]['id'] === 200 && $rows[0]['author']['username'] === 'author10';
            },
        ],
        'request-json-api' => [
            $parse("GET /api/v1/json-api?include=author&fields[chirps]=text HTTP/1.1\r\n" . $client),
            static function (NullResponse $response): bool {
                $page = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);

                return count($page['data']) === 50 && count($page['included']) === 10
                    && $page['data'][0]['attributes'] === ['text' => 'Chirp 200']
                    && $page['data'][0]['relationships']['author']['data']['id'] === '10'
                    && $page['included'][0]['attributes']['username'] === 'author10';
            },
        ],
        'request-chirp' => [
            $parse("GET /api/v1/chirps/150 HTTP/1.1\r\n" . $client),
            static fn (NullResponse $response): bool => (json_decode($response->content, true)['author']['username'] ?? null) === 'author10',
        ],
        'request-direct' => [$parse("GET /api/v1/direct/150 HTTP/1.1\r\n" . $client), $isChirp],
        'request-bound' => [$parse("GET /api/v1/bound/150 HTTP/1.1\r\n" . $client), $isChirp],
        'request-links' => [
            $parse("GET /api/v1/links HTTP/1.1\r\n" . $client),
            static fn (NullResponse $response): bool => json_decode($response->content, true, flags: JSON_THROW_ON_ERROR)
                === array_map(static fn (int $id): string => "http://localhost:8080/api/v1/chirps/{$id}", range(1, 20)),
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

    foreach ($requests as $name => [, $accepts]) {
        $response->status = 0;
        $response->content = '';
        $response->headers = [];
        $response->cookies = [];
        MicroBenchmark::runInCoroutine(static fn () => $scenarios[$name](1));

        if ($response->status !== 200 || ! $accepts($response)) {
            throw new RuntimeException("{$name} returned {$response->status}: " . substr($response->content, 0, 300));
        }
    }

    if ($telemetry !== null) {
        $telemetry->flush();
        $spans = $exporters->spans->getStorage()->exchangeArray([]);
        $servers = array_filter($spans, static fn (SpanDataInterface $span): bool => $span->getKind() === SpanKind::KIND_SERVER);
        $sampled = in_array($mode, ['sampled', 'traces'], true);
        $metrics = in_array($mode, ['sampled', 'unsampled', 'metrics'], true);

        if (count($servers) !== ($sampled ? count($requests) : 0)
            || ($exporters->metrics->collect(true) !== []) !== $metrics) {
            throw new RuntimeException('Unexpected OpenTelemetry output.');
        }

        unset($servers, $spans);

        // Drain before the SDK's bounded queue fills, even when a sample runs faster than the export timer.
        if ($sampled) {
            foreach ($scenarios as $name => $scenario) {
                $scenarios[$name] = static function (int $operations) use ($scenario, $telemetry, $exporters): void {
                    while ($operations > 0) {
                        $scenario(min(64, $operations));
                        $operations -= 64;
                        $telemetry->flushSignals(['traces']);
                        $exporters->spans->getStorage()->exchangeArray([]);
                    }
                };
            }
        }
    }

    if (isset($transport)) {
        $expected = $sentry === 'sampled' ? count($requests) : 0;

        if ($transport->transactions !== $expected || $transport->spans < $expected) {
            throw new RuntimeException('Unexpected Sentry transaction or span count.');
        }
    }

    if ($withTelescope) {
        $database = new PDO('sqlite:' . $databasePath);
        $counts = $database->query('select type, count(*) from telescope_entries group by type')->fetchAll(PDO::FETCH_KEY_PAIR);

        if (($counts['request'] ?? 0) !== count($requests) || empty($counts['model']) || empty($counts['query'])) {
            throw new RuntimeException('Expected Telescope to store requests, model hydrations and queries.');
        }

        unset($database);
    }

    $response->headers = null;
    $session->start();

    if ($session->previousUrl() !== 'http://example.test/account?tab=profile' || $session->previousRoute() !== 'account') {
        throw new RuntimeException('The web request did not save the session.');
    }

    if (function_exists('opcache_is_script_cached') && opcache_get_status(false)
        && ! opcache_is_script_cached($application->make('blade.compiler')->getCompiledPath($account))) {
        throw new RuntimeException('The account view is not cached. Set opcache.file_update_protection=0.');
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

    if ($sentry === 'sampled') {
        $hub = SentrySdk::getCurrentHub();
        $span = new Span(SpanContext::make()->setSampled(true));
        $cache = $application->make(CacheIntegration::class);
        $get = new RetrievingKey('array', 'item');
        $hit = new CacheHit('array', 'item', 1);
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'), 'database', '', ['driver' => 'sqlite']);
        $connection->setEventDispatcher($application->make('events'));
        $scenarios['sentry-cache'] = static function (int $operations) use ($cache, $get, $hit, $hub, $span): void {
            $hub->setSpan($span);

            for ($index = 0; $index < $operations; ++$index) {
                $cache->handleCacheEventsForTracing($get);
                $cache->handleCacheEventsForTracing($hit);
            }

            $hub->setSpan(null);
        };
        $scenarios['sentry-transaction'] = static function (int $operations) use ($connection, $hub, $span, $withoutSqliteHook): void {
            $hub->setSpan($span);
            $withoutSqliteHook(static function () use ($operations, $connection): void {
                for ($index = 0; $index < $operations; ++$index) {
                    $connection->beginTransaction();
                    $connection->logQuery('select 1', [], 0.2);
                    $connection->commit();
                }
            });
            $hub->setSpan(null);
        };

        $fetcher = new HypervelRequestFetcher;
        foreach (['plain', 'browser', 'json-post'] as $name) {
            $request = RequestBridge::createFromSwoole($requests["request-{$name}"][0]);
            $scenarios["sentry-fetch-{$name}"] = static function (int $operations) use ($request, $fetcher): void {
                RequestContext::set($request);

                for ($index = 0; $index < $operations; ++$index) {
                    $fetcher->fetchRequest();
                }

                RequestContext::forget();
            };
        }
    }

    MicroBenchmark::run($scenarios);
} finally {
    try {
        $telemetry?->shutdown();
        $application?->make(PoolManager::class)->purgeAll();
        $application?->terminate();
    } finally {
        if ($application !== null) {
            HandleExceptions::release($application);
        }

        unlink($databasePath);
    }
}
