<?php

declare(strict_types=1);

namespace Hypervel\Reverb;

use Hypervel\Contracts\Bus\Dispatcher as BusDispatcher;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Contracts\Redis\RedisUsage;
use Hypervel\Contracts\Redis\ReportsRedisUsage;
use Hypervel\Coordinator\Timer;
use Hypervel\Core\Events\AfterWorkerStart;
use Hypervel\Core\Events\BeforeServerStart;
use Hypervel\Core\Events\OnPipeMessage;
use Hypervel\Core\Events\OnWorkerExit;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Doctor\Support\Configured;
use Hypervel\Engine\Exceptions\CoroutineCreateException;
use Hypervel\RateLimiter\KeyResolver;
use Hypervel\RateLimiter\Limiter;
use Hypervel\RateLimiter\WorkerArrayStore;
use Hypervel\Reverb\Console\Commands\ClearStateCommand;
use Hypervel\Reverb\Console\Commands\InstallCommand;
use Hypervel\Reverb\Contracts\ApplicationProvider;
use Hypervel\Reverb\Contracts\Logger;
use Hypervel\Reverb\Jobs\PingInactiveConnections;
use Hypervel\Reverb\Jobs\PruneStaleConnections;
use Hypervel\Reverb\Loggers\NullLogger;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelConnectionManager;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Hypervel\Reverb\Protocols\Pusher\EventDispatcher;
use Hypervel\Reverb\Protocols\Pusher\Http\Controllers\ChannelController;
use Hypervel\Reverb\Protocols\Pusher\Http\Controllers\ChannelsController;
use Hypervel\Reverb\Protocols\Pusher\Http\Controllers\ChannelUsersController;
use Hypervel\Reverb\Protocols\Pusher\Http\Controllers\ConnectionsController;
use Hypervel\Reverb\Protocols\Pusher\Http\Controllers\EventsBatchController;
use Hypervel\Reverb\Protocols\Pusher\Http\Controllers\EventsController;
use Hypervel\Reverb\Protocols\Pusher\Http\Controllers\HealthCheckController;
use Hypervel\Reverb\Protocols\Pusher\Http\Controllers\UsersTerminateController;
use Hypervel\Reverb\Protocols\Pusher\Managers\ArrayChannelConnectionManager;
use Hypervel\Reverb\Protocols\Pusher\Managers\ArrayChannelManager;
use Hypervel\Reverb\Protocols\Pusher\MetricsHandler;
use Hypervel\Reverb\Protocols\Pusher\MetricType;
use Hypervel\Reverb\Protocols\Pusher\PendingMetric;
use Hypervel\Reverb\Protocols\Pusher\Server as PusherServer;
use Hypervel\Reverb\Protocols\Pusher\UserConnectionTerminator;
use Hypervel\Reverb\Servers\Hypervel\ChannelBroadcastPipeMessage;
use Hypervel\Reverb\Servers\Hypervel\Contracts\PubSubProvider;
use Hypervel\Reverb\Servers\Hypervel\Contracts\SharedState;
use Hypervel\Reverb\Servers\Hypervel\HttpServer;
use Hypervel\Reverb\Servers\Hypervel\MetricsRequestPipeMessage;
use Hypervel\Reverb\Servers\Hypervel\MetricsResponsePipeMessage;
use Hypervel\Reverb\Servers\Hypervel\ReverbRouter;
use Hypervel\Reverb\Servers\Hypervel\Scaling\SwooleTableSharedState;
use Hypervel\Reverb\Servers\Hypervel\TerminateUserPipeMessage;
use Hypervel\Reverb\Servers\Hypervel\WebSocketHandler;
use Hypervel\Reverb\Servers\Hypervel\WebSocketServer;
use Hypervel\Reverb\Webhooks\Contracts\WebhookDispatcher;
use Hypervel\Reverb\Webhooks\Contracts\WebhookSender;
use Hypervel\Reverb\Webhooks\DeferredWebhookManager;
use Hypervel\Reverb\Webhooks\HttpWebhookDispatcher;
use Hypervel\Reverb\Webhooks\QueuedWebhookSender;
use Hypervel\Reverb\Webhooks\WebhookBatchBuffer;
use Hypervel\Reverb\Webhooks\WebhookFlushScheduler;
use Hypervel\Server\Event;
use Hypervel\Server\ServerInterface;
use Hypervel\Server\TlsOptions;
use Hypervel\Support\Facades\Log;
use Hypervel\Support\FailureReporter;
use Hypervel\Support\ServiceProvider;
use InvalidArgumentException;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Swoole\Table;
use Throwable;

use function array_key_exists;
use function array_keys;
use function array_replace;
use function filter_var;
use function is_array;
use function is_string;
use function sprintf;

class ReverbServiceProvider extends ServiceProvider implements ReportsRedisUsage
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/reverb.php',
            'reverb'
        );

        $config = $this->app->make('config');
        if ($config->has('reverb.servers.reverb.scaling.connection')) {
            throw new InvalidArgumentException('Replace reverb.servers.reverb.scaling.connection with reverb.redis_connection.');
        }

        if (! $config->boolean('reverb.enabled')) {
            return;
        }

        $this->registerWebSocketServer();
        $this->registerReverbRouter();

        $this->app->singleton(ApplicationManager::class);
        $this->app->bind(
            ApplicationProvider::class,
            fn ($app) => $app->make(ApplicationManager::class)->driver()
        );

        if (! $this->app->bound(Logger::class)) {
            $this->app->instance(Logger::class, new NullLogger);
        }

        $this->app->singleton(ServerProviderManager::class);

        if (! $this->app->bound(ChannelManager::class)) {
            $this->app->alias(ArrayChannelManager::class, ChannelManager::class);
        }

        if (! $this->app->bound(ChannelConnectionManager::class)) {
            $this->app->bind(ChannelConnectionManager::class, ArrayChannelConnectionManager::class);
        }

        // WebSocketHandler keeps each connection in its owning worker for its lifetime,
        // so worker-local state reaches every message without shared I/O. Construct the
        // limiter directly so application rate-limiter config cannot replace the store.
        $this->app->when(PusherServer::class)
            ->needs(Limiter::class)
            ->give(static fn (): Limiter => new Limiter(
                new WorkerArrayStore,
                new KeyResolver('reverb-message-rate-limiter'),
            ));

        $this->app->singleton(WebhookDispatcher::class, HttpWebhookDispatcher::class);
        $this->app->singletonIf(WebhookSender::class, QueuedWebhookSender::class);
        $this->app->singleton(DeferredWebhookManager::class);

        $this->app->singleton(WebhookBatchBuffer::class, static function (Container $app): WebhookBatchBuffer {
            $connectionName = $app->make('config')->string('reverb.redis_connection');

            return new WebhookBatchBuffer(
                $app->make(RedisFactory::class)->connection($connectionName)
            );
        });

        $this->app->make(ServerProviderManager::class)->register();
    }

    public function reportRedisUsage(RedisUsage $usage): void
    {
        $config = $this->app->make(Repository::class);
        $configured = $this->app->make(Configured::class);
        if (! $config->boolean('reverb.enabled')) {
            return;
        }

        $scaling = $configured->string('reverb.default') === 'reverb'
            && $config->boolean('reverb.servers.reverb.scaling.enabled');

        if ($scaling) {
            $usage->connectionSetting('reverb.redis_connection');
            return;
        }

        if ($configured->string('reverb.apps.provider') !== 'config') {
            return;
        }

        foreach ($configured->array('reverb.apps.apps') ?? [] as $app) {
            $webhooks = is_array($app) ? $app['webhooks'] ?? null : null;
            if (! is_array($webhooks) || ! is_array($webhooks['batching'] ?? null)) {
                continue;
            }
            $url = $webhooks['url'] ?? null;
            $enabled = $webhooks['batching']['enabled'] ?? false;
            if (is_string($url) && $url !== '' && filter_var($enabled, FILTER_VALIDATE_BOOLEAN)) {
                $usage->connectionSetting('reverb.redis_connection');
                return;
            }
        }
    }

    private function prepareWebhookQueues(): void
    {
        $config = $this->app->make('config');
        if ($config->string('reverb.apps.provider') !== 'config') {
            return;
        }

        foreach ($config->array('reverb.apps.apps') as $app) {
            $webhooks = $app['webhooks'] ?? [];
            $url = $webhooks['url'] ?? null;
            if (! is_string($url) || $url === '') {
                continue;
            }

            $sender ??= $this->app->make(WebhookSender::class);
            if (array_key_exists('batching', $webhooks) && Application::batchingEnabled($webhooks['batching'])) {
                $scheduler ??= $this->app->make(WebhookFlushScheduler::class);
            }
        }
    }

    /**
     * Register the Reverb WebSocket server in the server configuration.
     *
     * Register the WebSocket port before ServerStartCommand reads server.servers.
     * The configuration is shared by all coroutines and must be set before workers start.
     */
    protected function registerWebSocketServer(): void
    {
        $config = $this->app->make('config');
        $reverbServer = $config->array('reverb.servers.reverb');

        $servers = $config->array('server.servers');
        /** @var array<string, mixed> $tlsConfiguration */
        $tlsConfiguration = $reverbServer['options']['tls'];
        $tls = TlsOptions::fromArray($tlsConfiguration);

        $servers[] = [
            'name' => 'reverb',
            'type' => ServerInterface::SERVER_WEBSOCKET,
            'host' => $reverbServer['host'],
            'port' => $reverbServer['port'],
            'sock_type' => $tls->socketType(),
            'callbacks' => [
                Event::ON_REQUEST => [HttpServer::class, 'onRequest'],
                Event::ON_HANDSHAKE => [WebSocketServer::class, 'onHandshake'],
                Event::ON_MESSAGE => [WebSocketServer::class, 'onMessage'],
                Event::ON_CLOSE => [WebSocketServer::class, 'onClose'],
            ],
            'settings' => $this->resolveServerSettings($tls),
        ];

        $config->set('server.servers', $servers);
    }

    /**
     * Resolve Swoole settings for the Reverb server.
     *
     * TLS uses the server package's options instead of package-owned
     * certificate discovery.
     *
     * @return array<string, mixed>
     */
    protected function resolveServerSettings(TlsOptions $tls): array
    {
        return array_replace([
            'open_websocket_ping_frame' => true,
            'open_websocket_pong_frame' => true,
        ], $tls->settings());
    }

    /**
     * Register the isolated Reverb router singleton.
     *
     * Routes are registered later in boot() so config overrides
     * (e.g. path prefix) are applied before route registration.
     */
    protected function registerReverbRouter(): void
    {
        $this->app->singleton(ReverbRouter::class, fn ($app) => new ReverbRouter(
            $app->make('events'),
            $app,
        ));
    }

    /**
     * Register all Reverb routes on the isolated router.
     */
    protected function registerRoutes(ReverbRouter $router): void
    {
        $path = $this->app->make('config')->string('reverb.servers.reverb.path');

        $router->prefix($path)->group(function () use ($router) {
            $router->get('/app/{appKey}', WebSocketHandler::class);

            $router->post('/apps/{appId}/events', EventsController::class);
            $router->post('/apps/{appId}/batch_events', EventsBatchController::class);
            $router->get('/apps/{appId}/connections', ConnectionsController::class);
            $router->get('/apps/{appId}/channels', ChannelsController::class);
            $router->get('/apps/{appId}/channels/{channel}', ChannelController::class);
            $router->get('/apps/{appId}/channels/{channel}/users', ChannelUsersController::class);
            $router->post('/apps/{appId}/users/{userId}/terminate_connections', UsersTerminateController::class);

            $router->get('/up', HealthCheckController::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                ClearStateCommand::class,
                InstallCommand::class,
            ]);

            $this->publishes([
                __DIR__ . '/../config/reverb.php' => config_path('reverb.php'),
            ], ['reverb', 'reverb-config']);
        }

        if (! $this->app->make('config')->boolean('reverb.enabled')) {
            return;
        }

        $this->registerRoutes($this->app->make(ReverbRouter::class));

        $this->app->make(ServerProviderManager::class)->boot();

        $this->app->make('events')->listen(BeforeServerStart::class, function (BeforeServerStart $event): void {
            if ($event->serverName === 'reverb') {
                $this->prepareWebhookQueues();
            }
        });

        $this->registerPeriodicTasks();
        $this->registerPipeMessageListener();
        $this->registerShutdownHandler();
    }

    /**
     * Register periodic tasks for connection cleanup and table monitoring.
     */
    protected function registerPeriodicTasks(): void
    {
        $events = $this->app->make('events');

        $events->listen(AfterWorkerStart::class, function (AfterWorkerStart $event) {
            if ($event->server->taskworker) {
                return;
            }

            (new Timer)->tick(60.0, $this->runPeriodicTasks(...));
        });
    }

    /**
     * Keep a failed connection check from delaying unrelated maintenance.
     */
    private function runPeriodicTasks(): void
    {
        foreach ([
            fn () => $this->app->make(BusDispatcher::class)->dispatch(new PruneStaleConnections),
            fn () => $this->app->make(BusDispatcher::class)->dispatch(new PingInactiveConnections),
            $this->checkTableCapacity(...),
            $this->scheduleWebhookFlushes(...),
        ] as $task) {
            try {
                $task();
            } catch (Throwable $exception) {
                FailureReporter::reportUnlessCanceled($exception);
            }
        }
    }

    /**
     * Register the pipe message listener for intra-node broadcast fan-out.
     */
    protected function registerPipeMessageListener(): void
    {
        $events = $this->app->make('events');

        $events->listen(OnPipeMessage::class, function (OnPipeMessage $event) {
            if ($event->data instanceof MetricsResponsePipeMessage) {
                $this->app->make(MetricsHandler::class)->receive($event->data);

                return;
            }

            if ($event->data instanceof MetricsRequestPipeMessage) {
                $message = $event->data;
                $application = $this->app->make(ApplicationProvider::class)->findById($message->appId);
                $metric = new PendingMetric(
                    $message->requestId,
                    $application,
                    MetricType::from($message->metricType),
                    $message->options,
                );
                $response = new MetricsResponsePipeMessage(
                    $message->requestId,
                    $this->app->make(MetricsHandler::class)->get($metric),
                );

                if (! $event->server->sendMessage($response, $event->fromWorkerId)) {
                    throw new RuntimeException(
                        "Unable to return Reverb metrics to worker [{$event->fromWorkerId}].",
                    );
                }

                return;
            }

            if ($event->data instanceof TerminateUserPipeMessage) {
                $message = $event->data;
                $application = $this->app->make(ApplicationProvider::class)->findById($message->appId);
                $this->app->make(UserConnectionTerminator::class)->terminate($application, $message->userId);

                return;
            }

            if (! $event->data instanceof ChannelBroadcastPipeMessage) {
                return;
            }

            $message = $event->data;
            $application = $this->app->make(ApplicationProvider::class)->findById($message->appId);
            $payload = $message->payload;
            $payload['channels'] = $message->channels;

            EventDispatcher::dispatchToChannels($application, $payload, $message->exceptSocketId, $message->internal);
        });
    }

    /**
     * Register the graceful shutdown handler for worker exit.
     *
     * Swoole invokes onWorkerExit outside a coroutine while the event loop is
     * still active. Mark webhooks as draining synchronously, then hand the
     * ordered cleanup phases to a coroutine so channel-backed connection
     * lifecycles and Redis operations can suspend cleanly.
     */
    protected function registerShutdownHandler(): void
    {
        $events = $this->app->make('events');

        $events->listen(OnWorkerExit::class, function (OnWorkerExit $event): void {
            if ($event->server->taskworker) {
                return;
            }

            $this->app->make(DeferredWebhookManager::class)->setDraining(true);

            try {
                Coroutine::create($this->runShutdownPhases(...));
            } catch (CoroutineCreateException $throwable) {
                $this->reportShutdownFailure($throwable);
            }
        });
    }

    /**
     * Run the ordered worker shutdown cleanup phases.
     */
    protected function runShutdownPhases(): void
    {
        try {
            $this->drainConnections();
        } catch (Throwable $throwable) {
            $this->reportShutdownFailure($throwable);
        }

        try {
            $this->disconnectScalingSubscriber();
        } catch (Throwable $throwable) {
            $this->reportShutdownFailure($throwable);
        }

        try {
            $this->scheduleWebhookFlushes();
        } catch (Throwable $throwable) {
            $this->reportShutdownFailure($throwable);
        }
    }

    /**
     * Drain all active WebSocket connections on this worker.
     *
     * Atomically takes each connection from the registry, runs Reverb
     * cleanup (channel unsubscribe, slot release, presence events),
     * then closes the transport with a 1001 Going Away close code.
     */
    public function drainConnections(): void
    {
        $handler = $this->app->make(WebSocketHandler::class);
        $exception = null;

        foreach (array_keys(WebSocketHandler::connections()) as $fd) {
            try {
                $lifecycle = WebSocketHandler::takeConnection($fd);

                if ($lifecycle === null) {
                    continue;
                }

                $handler->closeLifecycle(
                    $lifecycle,
                    fn () => $lifecycle->connection()?->disconnect(1001, 'Server restarting'),
                );
            } catch (Throwable $throwable) {
                $exception = Coroutine::preferCancellation($exception, $throwable);
            }
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Report a shutdown failure without interrupting remaining cleanup.
     */
    protected function reportShutdownFailure(Throwable $throwable): void
    {
        // @phpstan-ignore hypervel.cancellation.exactType (shutdown still reports cleanup failures carrying cancellation)
        if ($throwable instanceof CanceledException) {
            return;
        }

        try {
            if ($this->app->bound(ExceptionHandler::class)) {
                $this->app->make(ExceptionHandler::class)->report($throwable);

                return;
            }
        } catch (Throwable $reportingFailure) {
        }

        FailureReporter::log($throwable, $reportingFailure ?? null);
    }

    /**
     * Disconnect the Redis pub/sub subscriber if scaling is enabled.
     */
    protected function disconnectScalingSubscriber(): void
    {
        $serverProvider = $this->app->make(ServerProviderManager::class);

        if ($serverProvider->subscribesToEvents()) {
            $this->app->make(PubSubProvider::class)->disconnect();
        }
    }

    /**
     * Schedule flush jobs for webhook batches that need one.
     *
     * Runs every minute and when a worker exits. It picks up batches whose
     * flush job crashed and buffered events whose flush was never scheduled,
     * while the buffer's scheduling key lets only one worker dispatch each flush.
     */
    protected function scheduleWebhookFlushes(): void
    {
        $apps = $this->app->make(ApplicationProvider::class)->all();

        foreach ($apps as $app) {
            if (! $app->hasWebhooks()) {
                continue;
            }

            $webhooks = $app->webhooks();

            if (! $webhooks['batching']['enabled']) {
                continue;
            }

            $scheduler ??= $this->app->make(WebhookFlushScheduler::class);
            $buffer ??= $this->app->make(WebhookBatchBuffer::class);

            try {
                if ($buffer->shouldScheduleFlush($app->id())) {
                    $scheduler->schedule($app->id(), $buffer);
                }
            } catch (Throwable $exception) {
                // An unavailable Redis Cluster slot must not stop other applications' flushes.
                FailureReporter::reportUnlessCanceled($exception);
            }
        }
    }

    /**
     * Check Swoole Table capacity and log a warning if nearing the limit.
     */
    protected function checkTableCapacity(): void
    {
        $sharedState = $this->app->make(SharedState::class);

        if (! $sharedState instanceof SwooleTableSharedState) {
            return;
        }

        $this->checkSwooleTableUsage(
            $sharedState->table(),
            'Reverb shared state table is %.0f%% full (%d/%d rows). Increase reverb.servers.reverb.swoole_shared_state.rows to avoid connection failures.',
        );

        $this->checkSwooleTableUsage(
            $sharedState->lockTable(),
            'Reverb webhook lock table is %.0f%% full (%d/%d rows). Increase reverb.servers.reverb.swoole_shared_state.lock_rows to avoid missed webhook throttling.',
        );
    }

    /**
     * Check a Swoole Table's capacity and log a warning if above 80%.
     */
    protected function checkSwooleTableUsage(Table $table, string $messageFormat): void
    {
        $stats = $table->stats();
        // @phpstan-ignore offsetAccess.nonOffsetAccessible (the shared state tables exist once the server reports on them)
        $total = $stats['total_slice_num'];

        if ($total === 0) {
            return;
        }

        // @phpstan-ignore offsetAccess.nonOffsetAccessible (the shared state tables exist once the server reports on them)
        $used = $total - $stats['available_slice_num'];
        $usage = $used / $total;

        if ($usage > 0.8) {
            Log::warning(sprintf(
                $messageFormat,
                $usage * 100,
                // @phpstan-ignore offsetAccess.nonOffsetAccessible (the shared state tables exist once the server reports on them)
                $stats['num'],
                $table->getSize(),
            ));
        }
    }
}
