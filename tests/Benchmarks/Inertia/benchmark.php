#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Cookie\CookieValuePrefix;
use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\CoordinatorManager;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Http\Request;
use Hypervel\HttpServer\Server;
use Hypervel\Inertia\Inertia;
use Hypervel\Inertia\InertiaServiceProvider;
use Hypervel\Inertia\Middleware;
use Hypervel\Inertia\PropsResolver;
use Hypervel\Inertia\Response;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\Http\Fixtures\NullResponse;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use Swoole\Coroutine;
use Swoole\Http\Request as SwooleRequest;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

Bootstrapper::bootstrap();
$app = Application::create(options: [
    'load_environment_variables' => false,
    'extra' => ['providers' => [InertiaServiceProvider::class]],
]);

try {
    $assets = 'https://example.test/assets';
    $app->make('config')->set([
        'app.asset_url' => $assets,
        'inertia.devtools.enabled' => false,
        'session.driver' => 'array',
        'session.lottery' => [0, 100],
    ]);

    $items = array_map(static fn (int $id): array => [
        'id' => $id,
        'subject' => 'Release',
        'read' => false,
        'owner' => ['id' => 2, 'name' => 'Ada'],
        'tag' => null,
        'link' => '/activity/' . $id,
    ], range(1, 50));
    $props = static fn (): array => [
        'notifications' => static fn (): array => $items,
        'filters' => ['state' => 'open', 'options' => ['old', 'new']],
        'related' => Inertia::optional(static fn () => throw new RuntimeException('Unexpected optional prop.')),
        'counts' => Inertia::defer(static fn (): array => ['unread' => 13]),
        'preferences' => Inertia::once(static fn (): array => ['color' => 'blue']),
    ];

    $app->make('router')->middleware(['web', Middleware::class])->get('/dashboard', static function (Request $request) use ($props): Response {
        Inertia::share(['name' => 'Inbox', 'auth' => ['user' => $request->session()->get('user')]]);

        return Inertia::render('Dashboard', $props());
    });

    $server = new Server($app);
    $server->bootstrapForServer('http');
    CoordinatorManager::until(Constants::WORKER_START)->resume();

    $session = $app->make('session')->driver();
    $user = ['id' => 123, 'name' => 'Ada'];
    $session->put('user', $user);
    $session->save();
    $encrypter = $app->make('encrypter');
    $cookie = CookieValuePrefix::create($session->getName(), $encrypter->getKey()) . $session->getId();
    $header = "GET /dashboard?tab=activity HTTP/1.1\r\nHost: example.test\r\nAccept: text/html\r\n"
        . 'Cookie: ' . $session->getName() . '=' . rawurlencode($encrypter->encryptString($cookie)) . "\r\n"
        . "X-Requested-With: XMLHttpRequest\r\nX-Inertia: true\r\nX-Inertia-Version: " . hash('xxh128', $assets) . "\r\n";

    $scenarios = [];
    foreach (['visit' => '', 'reload' => "X-Inertia-Partial-Component: Dashboard\r\nX-Inertia-Partial-Data: counts\r\n"] as $name => $extra) {
        $raw = $header . $extra . "\r\n";
        $request = SwooleRequest::create();

        if ($request->parse($raw) !== strlen($raw) || ! $request->isCompleted()) {
            throw new RuntimeException('The raw request did not parse.');
        }

        $response = new NullResponse;
        $handler = static fn () => $server->onRequest($request, $response);
        $scenarios[$name] = static function (int $operations) use ($handler): void {
            for ($index = 0; $index < $operations; ++$index) {
                $id = Coroutine::create($handler);

                if (Coroutine::exists($id)) {
                    Coroutine::join([$id]);
                }
            }
        };

        MicroBenchmark::runInCoroutine(static fn () => $scenarios[$name](1));
        $page = json_decode($response->content, true, flags: JSON_THROW_ON_ERROR);

        $expected = $name === 'visit'
            ? [
                'errors' => [],
                'name' => 'Inbox',
                'auth' => ['user' => $user],
                'notifications' => $items,
                'filters' => ['state' => 'open', 'options' => ['old', 'new']],
                'preferences' => ['color' => 'blue'],
            ]
            : ['errors' => [], 'counts' => ['unread' => 13]];

        if ($response->status !== 200 || $page['url'] !== '/dashboard?tab=activity' || $page['props'] !== $expected
            || ($name === 'visit' && $page['deferredProps']['default'] !== ['counts'])) {
            throw new RuntimeException("Unexpected Inertia response for {$name}.");
        }
    }

    $full = Request::create('/dashboard?tab=activity');
    $full->headers->set('X-Inertia', 'true');
    $only = clone $full;
    $only->headers->add(['X-Inertia-Partial-Component' => 'Dashboard', 'X-Inertia-Partial-Data' => 'notifications']);
    $except = clone $full;
    $except->headers->add(['X-Inertia-Partial-Component' => 'Dashboard', 'X-Inertia-Partial-Except' => 'notifications.0.owner']);
    $shared = ['errors' => Inertia::always((object) []), 'name' => 'Inbox', 'auth' => ['user' => $user]];
    $plain = ['notifications' => $items];
    $mixed = $items;
    $mixed[49]['owner'] = static fn (): array => $user;

    foreach ([
        'props' => [$full, $props()],
        'only' => [$only, $plain],
        'except' => [$except, $plain],
        'late-closure' => [$full, ['notifications' => $mixed]],
    ] as $name => [$request, $values]) {
        $scenarios[$name] = static function (int $operations) use ($request, $shared, $values): void {
            for ($index = 0; $index < $operations; ++$index) {
                (new PropsResolver($request, 'Dashboard'))->resolve($shared, $values);
            }
        };
    }

    $scenarios['broadcast'] = static function (int $operations) use ($full, $plain): void {
        for ($index = 0; $index < $operations; ++$index) {
            (new PropsResolver($full, 'Dashboard'))->resolveBroadcastProps($plain);
        }
    };

    MicroBenchmark::run($scenarios);
} finally {
    try {
        $app->terminate();
    } finally {
        HandleExceptions::release($app);
    }
}
