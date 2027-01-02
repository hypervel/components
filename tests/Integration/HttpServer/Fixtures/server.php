<?php

declare(strict_types=1);

use Hypervel\Contracts\Http\Kernel as KernelContract;
use Hypervel\Contracts\Log\StdoutLoggerInterface;
use Hypervel\Engine\Coroutine;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Response as HypervelResponse;
use Hypervel\Http\UploadedFile;
use Hypervel\HttpServer\Events\RequestHandled;
use Hypervel\HttpServer\Events\RequestReceived;
use Hypervel\HttpServer\Events\RequestTerminated;
use Hypervel\HttpServer\Events\ResponseSent;
use Hypervel\HttpServer\Server as HttpServer;
use Hypervel\Routing\Router;
use Hypervel\Server\Event;
use Hypervel\Server\Server;
use Hypervel\Server\ServerFactory;
use Hypervel\Support\Facades\Storage;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application as TestbenchApplication;
use Swoole\Constant;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

use function Hypervel\Support\swoole_hook_flags;

require_once __DIR__ . '/../../../../vendor/autoload.php';

$dotenvPath = dirname(__DIR__, 4);
if (file_exists($dotenvPath . '/.env')) {
    Dotenv\Dotenv::createUnsafeImmutable($dotenvPath)->load();
}

Bootstrapper::bootstrap();

$_SERVER['APP_RUNNING_IN_CONSOLE'] = 'false';

$app = TestbenchApplication::create();

$config = $app->make('config');
$config->set('auth.guards', ['admin.api' => $config->array('auth.guards.web')] + $config->array('auth.guards'));
$config->set('server.mode', SWOOLE_BASE);
$config->set('server.servers', [[
    'name' => 'http-integration',
    'type' => Server::SERVER_HTTP,
    'host' => '0.0.0.0',
    'port' => 19506,
    'sock_type' => SWOOLE_SOCK_TCP,
    'callbacks' => [
        Event::ON_REQUEST => [HttpServer::class, 'onRequest'],
    ],
]]);
$config->set('server.settings.' . Constant::OPTION_WORKER_NUM, 1);
$config->set('server.settings.' . Constant::OPTION_OPEN_HTTP2_PROTOCOL, true);
$config->set('server.settings.' . Constant::OPTION_ENABLE_STATIC_HANDLER, false);
$config->set('server.settings.' . Constant::OPTION_HTTP_COMPRESSION, false);
$config->set('server.settings.' . Constant::OPTION_PACKAGE_MAX_LENGTH, 64 * 1024);
$config->set('server.settings.' . Constant::OPTION_UPLOAD_MAX_FILESIZE, 1024 * 1024);
// The HTTP/2 PING test needs its large response to fill the output buffer while the client isn't reading.
$config->set('server.settings.' . Constant::OPTION_SOCKET_BUFFER_SIZE, 64 * 1024);

$app->make(KernelContract::class)->pushMiddleware(HttpServerIntegrationMiddleware::class);

$state = new HttpServerIntegrationState;
$app->instance(HttpServerIntegrationState::class, $state);

$events = $app->make('events');

// The state read relies on the target's non-yielding termination path
// completing its deferred event before the next request is processed.
$events->listen(RequestReceived::class, function (RequestReceived $event) use ($state): void {
    $token = $event->request->query('token');

    if ($event->request->getPathInfo() !== '/lifecycle-state'
        || ! is_string($token)
        || $token === ''
    ) {
        return;
    }

    $state->lifecycles[$token]['received'] = [
        'path' => $event->request->getPathInfo(),
    ];
});
$events->listen(RequestHandled::class, function (RequestHandled $event) use ($state): void {
    $path = $event->request->getPathInfo();
    $token = $event->request->query('token');

    if (! in_array($path, ['/lifecycle-target', '/failure'], true)
        || ! is_string($token)
        || $token === ''
    ) {
        return;
    }

    $state->lifecycles[$token]['handled'] = [
        'path' => $event->request->getPathInfo(),
        'status' => $event->response->getStatusCode(),
        'exception' => $event->exception?->getMessage(),
        'response_exception' => $event->response instanceof HypervelResponse
            ? $event->response->exception?->getMessage()
            : null,
    ];
});
$events->listen(RequestTerminated::class, function (RequestTerminated $event) use ($state): void {
    $path = $event->request->getPathInfo();
    $token = $event->request->query('token');

    if (! in_array($path, ['/lifecycle-target', '/failure'], true)
        || ! is_string($token)
        || $token === ''
    ) {
        return;
    }

    $state->lifecycles[$token]['terminated'] = [
        'path' => $event->request->getPathInfo(),
        'status' => $event->response->getStatusCode(),
        'exception' => $event->exception?->getMessage(),
        'response_exception' => $event->response instanceof HypervelResponse
            ? $event->response->exception?->getMessage()
            : null,
    ];
});
$events->listen(ResponseSent::class, function (ResponseSent $event) use ($state): void {
    $token = $event->request->query('token');

    if ($event->request->getPathInfo() !== '/response-header'
        || ! is_string($token)
        || $token === ''
    ) {
        return;
    }

    $state->responseHeaders[$token] = bin2hex($event->response->headers->get('X-Test'));
});

$filesystem = new Filesystem;
$filesystem->ensureDirectoryExists(storage_path('app/private'));
$filesystem->ensureDirectoryExists(storage_path('framework/testing'));

$binaryPath = storage_path('framework/testing/http-server-binary.txt');
$filesystem->put($binaryPath, '0123456789abcdefghijklmnopqrstuvwxyz');
Storage::disk('local')->put('http-server-storage.txt', 'storage response body');

$router = $app->make(Router::class);
$router->get('/up', fn (): string => 'up');
$router->get('/', fn (Request $request): string => $request->getRequestUri());
$router->match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], '/inspect', function (Request $request): JsonResponse {
    $file = $request->file('upload');

    return new JsonResponse([
        'method' => $request->getMethod(),
        'uri' => $request->getRequestUri(),
        'query' => $request->query->all(),
        'request' => $request->request->all(),
        'json' => $request->json()->all(),
        'content' => $request->getContent(),
        'header' => $request->header('X-Integration'),
        'file' => $file instanceof UploadedFile ? [
            'name' => $file->getClientOriginalName(),
            'path' => $file->getClientOriginalPath(),
            'type' => $file->getClientMimeType(),
            'contents' => $file->getContent(),
        ] : null,
    ]);
});
$router->match(['QUERY'], '/query', fn (Request $request): JsonResponse => new JsonResponse([
    'method' => $request->getMethod(),
    'query' => $request->query->all(),
    'request' => $request->request->all(),
    'content' => $request->getContent(),
]));
$router->get('/context', function (Request $request): string {
    usleep(20_000);

    return (string) $request->query('value');
});
$router->get('/cookies', function (): Response {
    $response = new Response('cookies');
    $response->headers->setCookie(
        Cookie::create('raw', 'a%2Fb')->withRaw()->withPartitioned()
    );

    return $response;
});
$router->get('/remember-cookie', function (Request $request) use ($app): Response {
    $name = $app->make('auth')->guard('admin.api')->getRecallerName();
    $response = new Response($request->cookies->get($name));
    $response->headers->setCookie(Cookie::create($name, 'remembered'));

    return $response;
});
$router->get('/response-header', function (): Response {
    // Build the value at runtime so it has the same refcounted storage as application header values.
    $value = implode('', ['value', "\t "]);

    return new Response('response header', headers: ['X-Test' => $value]);
});
$router->get('/response-header-state', function (Request $request) use ($state): JsonResponse {
    $token = $request->query('token');

    if (! is_string($token) || $token === '') {
        return new JsonResponse([]);
    }

    $value = $state->responseHeaders[$token] ?? null;
    unset($state->responseHeaders[$token]);

    return new JsonResponse(['value' => $value]);
});
$router->get('/callback-stream', fn (): Response => response()->stream(function (): void {
    echo 'callback-';
    echo 'stream';
}));
$router->get('/iterable-stream', fn (): Response => response()->stream(function (): iterable {
    yield 'iterable-';
    yield 'stream';
}));
$router->get('/storage-stream', fn (): Response => Storage::disk('local')->response('http-server-storage.txt'));
$router->get('/binary', fn (): Response => response()->file($binaryPath));
$router->get('/shrinking-binary', function () use ($filesystem): Response {
    $path = storage_path('framework/testing/shrinking-binary.txt');
    $filesystem->put($path, 'original contents');

    return response()->file($path);
});
$router->get('/temporary-binary', function (): Response {
    $file = new SplTempFileObject;
    $file->fwrite('temporary binary body');
    $file->rewind();

    return response()->file($file);
});
$router->get('/delete-binary', function () use ($filesystem, $state): Response {
    $state->deletePath = storage_path('framework/testing/delete-' . bin2hex(random_bytes(8)) . '.txt');
    $filesystem->put($state->deletePath, 'delete after send');

    return response()->file($state->deletePath)->deleteFileAfterSend();
});
$router->get('/delete-state', fn (): JsonResponse => new JsonResponse([
    'exists' => $state->deletePath !== null && file_exists($state->deletePath),
]));
$router->get('/large-response', fn (): string => str_repeat('a', 16 * 1024 * 1024));
$router->get('/pid', fn (): string => (string) getmypid());
$router->get('/disconnect-stream', function () use ($state): Response {
    $state->streamReleased = false;

    return response()->stream(function () use ($state): iterable {
        try {
            for ($chunk = 0; $chunk < 100; ++$chunk) {
                yield str_repeat((string) ($chunk % 10), 65_536);
                usleep(10_000);
            }
        } finally {
            $state->streamReleased = true;
        }
    });
});
$router->get('/stream-state', fn (): JsonResponse => new JsonResponse([
    'released' => $state->streamReleased,
]));
$router->get('/lifecycle-target', fn (): Response => new Response('lifecycle'));
$router->get('/lifecycle-state', function (Request $request) use ($state): JsonResponse {
    $token = $request->query('token');

    if (! is_string($token) || $token === '') {
        return new JsonResponse([]);
    }

    $lifecycle = $state->lifecycles[$token] ?? [];
    unset($state->lifecycles[$token]);

    return new JsonResponse($lifecycle);
});
$router->get('/failure', fn () => throw new RuntimeException('integration failure'));

Coroutine::set(['hook_flags' => swoole_hook_flags()]);

$serverFactory = $app->make(ServerFactory::class)
    ->setEventDispatcher($app->make('events'))
    ->setLogger($app->make(StdoutLoggerInterface::class));

$serverFactory->configure($app->make('config')->array('server'));
$serverFactory->start();

class HttpServerIntegrationMiddleware
{
    /**
     * Adjust responses after the router has prepared them.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-After-Middleware', 'true');

        if ($request->getPathInfo() === '/shrinking-binary') {
            // The router has already prepared the response with the original file size.
            file_put_contents(storage_path('framework/testing/shrinking-binary.txt'), 'short');
        }

        return $response;
    }
}

class HttpServerIntegrationState
{
    public bool $streamReleased = false;

    public ?string $deletePath = null;

    /**
     * @var array<string, string>
     */
    public array $responseHeaders = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $lifecycles = [];
}
