<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb;

use Hypervel\Container\Container;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Testing\Concerns\InteractsWithSwooleTables;
use Hypervel\Http\Request;
use Hypervel\Reverb\Application;
use Hypervel\Reverb\Connection as ReverbConnection;
use Hypervel\Reverb\Contracts\ApplicationProvider;
use Hypervel\Reverb\Contracts\Connection as ConnectionContract;
use Hypervel\Reverb\Protocols\Pusher\Channels\ChannelConnection;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Hypervel\Reverb\Protocols\Pusher\EventHandler;
use Hypervel\Reverb\Protocols\Pusher\Managers\ScopedChannelManager;
use Hypervel\Reverb\ReverbServiceProvider;
use Hypervel\Reverb\Servers\Hypervel\Connection as WebSocketConnection;
use Hypervel\Reverb\Servers\Hypervel\ConnectionLifecycle;
use Hypervel\Reverb\Servers\Hypervel\ReverbRouter;
use Hypervel\Reverb\Servers\Hypervel\Scaling\SwooleTableSharedState;
use Hypervel\Reverb\Servers\Hypervel\WebSocketHandler;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Testbench\Attributes\WithEnv;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\TestResponse;
use Hypervel\Tests\Reverb\Fixtures\FakeConnection;
use Hypervel\WebSocketServer\Sender;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use ReflectionProperty;
use Swoole\Server;
use Swoole\WebSocket\Server as WebSocketServer;
use Throwable;

use function array_replace;
use function explode;
use function hash_hmac;
use function implode;
use function json_encode;
use function md5;
use function rand;
use function range;
use function sort;
use function strlen;
use function time;

#[WithEnv('REVERB_SWOOLE_SHARED_STATE_ROWS', '64')]
#[WithEnv('REVERB_SWOOLE_SHARED_STATE_LOCK_ROWS', '64')]
class ReverbTestCase extends TestCase
{
    use InteractsWithSwooleTables;
    use VerifiesDoubles;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->resolving(SwooleTableSharedState::class, function (SwooleTableSharedState $state): void {
            $this->trackSwooleTable($state->table(), $state->lockTable());
        });
    }

    /**
     * Get package providers.
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [
            ReverbServiceProvider::class,
        ];
    }

    /**
     * Define environment setup.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $config = $app->make('config');
        $application = $config->array('reverb.apps.apps.0');

        $config->set('reverb.apps.apps', [
            array_replace($application, [
                'key' => 'reverb-key',
                'secret' => 'reverb-secret',
                'app_id' => '123456',
                'options' => [
                    'host' => 'localhost',
                    'port' => 443,
                    'scheme' => 'https',
                    'useTLS' => true,
                ],
            ]),
        ]);

        $redisConnection = array_replace($config->array('database.redis.default'), [
            'url' => null,
            'host' => '127.0.0.1',
            'port' => 6379,
            'database' => 0,
            'pool' => array_replace($config->array('database.redis.default.pool'), [
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'connect_timeout' => 10.0,
                'wait_timeout' => 3.0,
                'heartbeat_interval' => null,
                'max_idle_time' => 60.0,
            ]),
        ]);

        $config->set('database.redis.default', $redisConnection);
        $config->set('database.redis.queue', $redisConnection);
        $config->set('database.redis.reverb', $redisConnection);

        $server = Double::for(Server::class)->strict();
        $server->allows('sendMessage')->returns(true);
        $server->setting = ['worker_num' => 1];
        $server->worker_id = 0;
        $app->instance(Server::class, $server);
    }

    /**
     * Get the currently configured complete webhook record.
     *
     * The base environment preserves the shipped record so tests can replace
     * individual members without relying on source-level defaults.
     */
    protected function webhookConfig(): array
    {
        return config()->array('reverb.apps.apps.0.webhooks');
    }

    /**
     * Create a defined number of channel connections.
     *
     * @return array<int, ChannelConnection>
     */
    protected static function factory(int $count = 1, array $data = []): array
    {
        return Collection::make(range(1, $count))->map(function () use ($data) {
            return new ChannelConnection(new FakeConnection((string) Str::uuid()), $data);
        })->all();
    }

    /**
     * Generate a valid Pusher authentication signature.
     */
    protected static function validAuth(string $connectionId, string $channel, ?string $data = null): string
    {
        $signature = "{$connectionId}:{$channel}";

        if ($data) {
            $signature .= ":{$data}";
        }

        return 'app-key:' . hash_hmac('sha256', $signature, 'reverb-secret');
    }

    /**
     * Return a scoped channel manager for the default app.
     */
    protected function channels(?Application $app = null): ScopedChannelManager
    {
        return $this->app->make(ChannelManager::class)
            ->for($app ?: $this->app->make(ApplicationProvider::class)->all()->first());
    }

    /**
     * Subscribe a FakeConnection to a channel via the protocol layer.
     *
     * Returns the FakeConnection so tests can inspect received messages
     * or use its ID for socket_id exclusion.
     */
    protected function subscribeConnection(
        string $channel,
        ?array $userData = null,
        ?FakeConnection $connection = null,
        ?Application $app = null,
    ): FakeConnection {
        $connection ??= new FakeConnection;
        $app ??= $this->app->make(ApplicationProvider::class)->all()->first();

        $handler = new EventHandler($this->app->make(ChannelManager::class));

        $data = $userData !== null ? json_encode($userData) : null;
        $auth = null;

        if (Str::startsWith($channel, ['private-', 'presence-'])) {
            $auth = static::validAuth($connection->id(), $channel, $data);
        }

        $handler->handle($connection, 'pusher:connection_established');
        $handler->subscribe($connection, $channel, $auth, $data);

        // Clear received messages so tests start with a clean slate
        $connection->resetReceived();

        return $connection;
    }

    /**
     * Create a Reverb connection with a controlled native transport.
     */
    protected function createReverbConnection(?Sender $sender = null, ?int $fd = null): ReverbConnection
    {
        if ($sender === null) {
            $server = Double::for(WebSocketServer::class)->strict();
            $server->allows('push')->returns(true);
            $server->allows('disconnect')->returns(true);
            $sender = $this->createSender($server);
        }

        $wsConnection = new WebSocketConnection($sender, $fd ?? rand(1, 99999));
        $app = $this->app->make(ApplicationProvider::class)->all()->first();

        return new ReverbConnection($wsConnection, $app, null);
    }

    /**
     * Create a real sender backed by an isolated native server.
     */
    protected function createSender(WebSocketServer $server): Sender
    {
        $server->allows('connection_info')->returns(['websocket_status' => WEBSOCKET_STATUS_ACTIVE]);
        $container = new Container;
        $container->instance(Server::class, $server);

        return new Sender($container);
    }

    /**
     * Register an established connection lifecycle.
     */
    protected function addToWebSocketHandler(int $fd, ConnectionContract $connection): ConnectionLifecycle
    {
        $connection->markEstablished();
        $lifecycle = new ConnectionLifecycle($fd);
        $lifecycle->attach($connection);

        $reflection = new ReflectionProperty(WebSocketHandler::class, 'connections');
        $connections = $reflection->getValue();
        $connections[$fd] = $lifecycle;
        $reflection->setValue(null, $connections);

        return $lifecycle;
    }

    /**
     * Send a signed GET request to a Reverb HTTP API endpoint.
     *
     * Dispatches through the isolated ReverbRouter, matching the
     * production path (not the global app Router).
     */
    protected function signedRequest(
        string $path,
        string $appId = '123456',
        string $key = 'reverb-key',
        string $secret = 'reverb-secret',
        ?int $timestamp = null,
    ): TestResponse {
        $uri = $this->buildSignedUri('GET', $path, '', $appId, $key, $secret, $timestamp);

        return $this->dispatchThroughReverbRouter(
            Request::create($uri, 'GET')
        );
    }

    /**
     * Send a signed POST request to a Reverb HTTP API endpoint.
     *
     * Dispatches through the isolated ReverbRouter, matching the
     * production path (not the global app Router).
     */
    protected function signedPostRequest(
        string $path,
        ?array $data = [],
        string $appId = '123456',
        string $key = 'reverb-key',
        string $secret = 'reverb-secret',
        ?int $timestamp = null,
    ): TestResponse {
        $body = $data !== null ? json_encode($data) : '';

        $uri = $this->buildSignedUri('POST', $path, $body, $appId, $key, $secret, $timestamp);

        return $this->dispatchThroughReverbRouter(
            Request::create($uri, 'POST', server: [
                'CONTENT_TYPE' => 'application/json',
                'CONTENT_LENGTH' => (string) strlen($body),
            ], content: $body)
        );
    }

    /**
     * Send a GET request through the isolated ReverbRouter.
     */
    protected function reverbGet(string $uri): TestResponse
    {
        return $this->dispatchThroughReverbRouter(
            Request::create($uri, 'GET')
        );
    }

    /**
     * Send a request through the isolated ReverbRouter.
     */
    protected function reverbCall(
        string $method,
        string $uri,
        array $server = [],
        ?string $content = null,
    ): TestResponse {
        return $this->dispatchThroughReverbRouter(
            Request::create($uri, $method, server: $server, content: $content)
        );
    }

    /**
     * Dispatch a request through the isolated ReverbRouter.
     *
     * Mirrors the production HttpServer::onRequest path, including
     * exception handling via the app's ExceptionHandler.
     */
    protected function dispatchThroughReverbRouter(Request $request): TestResponse
    {
        RequestContext::set($request);

        try {
            $response = $this->app->make(ReverbRouter::class)->dispatch($request);
        } catch (Throwable $throwable) {
            $handler = $this->app->make(ExceptionHandler::class);
            $response = $handler->render($request, $throwable);
        }

        return TestResponse::fromBaseResponse($response);
    }

    /**
     * Build a signed URI with Pusher authentication query parameters.
     *
     * The signature string format is: "METHOD\n/apps/{appId}/{path}\n{sorted_query}"
     * matching the Pusher HTTP API authentication spec.
     */
    private function buildSignedUri(
        string $method,
        string $path,
        string $body,
        string $appId,
        string $key,
        string $secret,
        ?int $timestamp = null,
    ): string {
        $timestamp ??= time();

        // Separate existing query params from path
        $queryString = Str::contains($path, '?') ? Str::after($path, '?') : '';
        $path = Str::before($path, '?');

        // Build auth params
        $auth = "auth_key={$key}&auth_timestamp={$timestamp}&auth_version=1.0";
        $query = $queryString !== '' ? "{$queryString}&{$auth}" : $auth;

        // Sort query params
        $params = explode('&', $query);
        sort($params);
        $query = implode('&', $params);

        // Add body MD5 if body is present
        if ($body !== '') {
            $query .= '&body_md5=' . md5($body);
        }

        // Compute signature — path is WITHOUT any configured prefix,
        // matching how Pusher client SDKs sign requests
        $signatureString = "{$method}\n/apps/{$appId}/{$path}\n{$query}";
        $signature = hash_hmac('sha256', $signatureString, $secret);

        return "/apps/{$appId}/{$path}?{$query}&auth_signature={$signature}";
    }
}
