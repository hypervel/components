<?php

declare(strict_types=1);

namespace Hypervel\Broadcasting;

use Ably\AblyRest;
use Ably\PubSub\PubSubHttpClient;
use Ably\PubSub\Server as AblyServer;
use Closure;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Multiplexing;
use Hypervel\Broadcasting\Broadcasters\Ably2Broadcaster;
use Hypervel\Broadcasting\Broadcasters\AblyBroadcaster;
use Hypervel\Broadcasting\Broadcasters\Broadcaster as BaseBroadcaster;
use Hypervel\Broadcasting\Broadcasters\LogBroadcaster;
use Hypervel\Broadcasting\Broadcasters\MercureBroadcaster;
use Hypervel\Broadcasting\Broadcasters\NullBroadcaster;
use Hypervel\Broadcasting\Broadcasters\PusherBroadcaster;
use Hypervel\Broadcasting\Broadcasters\RedisBroadcaster;
use Hypervel\Broadcasting\Mercure\CreatesMercureDrivers;
use Hypervel\Bus\DispatchLockContext;
use Hypervel\Bus\UniqueLock;
use Hypervel\Contracts\Broadcasting\Broadcaster;
use Hypervel\Contracts\Broadcasting\Factory as BroadcastingFactoryContract;
use Hypervel\Contracts\Broadcasting\ShouldBeUnique;
use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Contracts\Broadcasting\ShouldBroadcastNow;
use Hypervel\Contracts\Broadcasting\ShouldRescue;
use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcher;
use Hypervel\Contracts\Foundation\CachesRoutes;
use Hypervel\Contracts\ObjectPool\Factory as PoolFactory;
use Hypervel\Contracts\ObjectPool\InvalidatesPool;
use Hypervel\Contracts\Queue\Factory as Queue;
use Hypervel\Contracts\Queue\ShouldQueueViaOutbox;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Contracts\Routing\Registrar;
use Hypervel\Contracts\Telescope\TelescopeTag;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Foundation\Http\Middleware\PreventRequestForgery;
use Hypervel\Http\Client\Guzzle\HandlerFactory;
use Hypervel\Http\Request;
use Hypervel\ObjectPool\Concerns\HasPoolProxy;
use Hypervel\Queue\Attributes\Connection as ConnectionAttribute;
use Hypervel\Queue\Attributes\Queue as QueueAttribute;
use Hypervel\Queue\Attributes\ReadsQueueAttributes;
use Hypervel\Queue\Events\UniqueJobSkipped;
use Hypervel\Redis\RedisConfig;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Queue\Concerns\ResolvesQueueRoutes;
use Hypervel\Support\RebindsCallbacksToSelf;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Pusher\Pusher;
use ReflectionException;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use UnitEnum;

use function array_merge;
use function array_unique;
use function array_values;
use function class_exists;
use function Hypervel\Support\enum_value;
use function in_array;
use function is_null;
use function is_object;
use function method_exists;

/**
 * @mixin BaseBroadcaster
 */
class BroadcastManager implements BroadcastingFactoryContract
{
    use CreatesMercureDrivers;
    use HasPoolProxy;
    use ReadsQueueAttributes;
    use RebindsCallbacksToSelf;
    use ResolvesQueueRoutes;

    /**
     * The array of resolved broadcast drivers.
     *
     * @var array<array-key, Broadcaster>
     */
    protected array $drivers = [];

    /**
     * The registered custom driver creators.
     *
     * @var array<string, Closure>
     */
    protected array $customCreators = [];

    /**
     * The array of drivers which will be wrapped as pool proxies.
     *
     * @var list<string>
     */
    protected array $poolableDrivers = [];

    /**
     * Extra middleware appended to the default broadcast auth routes.
     *
     * @var list<string>
     */
    protected static array $defaultRouteMiddleware = [];

    /**
     * Create a new manager instance.
     */
    public function __construct(
        protected Container $app,
    ) {
    }

    /**
     * Append middleware to the default broadcast authentication routes.
     *
     * The middleware list persists in shared static state for the worker
     * lifetime and applies whenever routes() or userRoutes() uses its default
     * attributes.
     */
    #[BootOnly]
    public static function appendDefaultRouteMiddleware(string ...$middleware): void
    {
        static::$defaultRouteMiddleware = array_values(array_unique([
            ...static::$defaultRouteMiddleware,
            ...$middleware,
        ]));
    }

    /**
     * Register the routes for handling broadcast channel authentication and sockets.
     *
     * @param null|array<string, mixed> $attributes
     */
    public function routes(?array $attributes = null): void
    {
        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }

        $attributes = $attributes ?: [
            'middleware' => ['web', ...static::$defaultRouteMiddleware],
        ];

        /** @var Registrar $router */
        $router = $this->app->make('router');

        $router->group($attributes, function ($router) {
            $router->match(
                ['get', 'post'],
                '/broadcasting/auth',
                '\\' . BroadcastController::class . '@authenticate'
            )->withoutMiddleware([PreventRequestForgery::class]);
        });
    }

    /**
     * Register the routes for handling broadcast user authentication.
     *
     * @param null|array<string, mixed> $attributes
     */
    public function userRoutes(?array $attributes = null): void
    {
        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }

        $attributes = $attributes ?: [
            'middleware' => ['web', ...static::$defaultRouteMiddleware],
        ];

        /** @var Registrar $router */
        $router = $this->app->make('router');

        $router->group($attributes, function ($router) {
            $router->match(
                ['get', 'post'],
                '/broadcasting/user-auth',
                '\\' . BroadcastController::class . '@authenticateUser'
            )->withoutMiddleware([PreventRequestForgery::class]);
        });
    }

    /**
     * Register the routes for handling broadcast authentication and sockets.
     *
     * Alias of "routes" method.
     *
     * @param null|array<string, mixed> $attributes
     */
    public function channelRoutes(?array $attributes = null): void
    {
        $this->routes($attributes);
    }

    /**
     * Get the socket ID for the given request.
     */
    public function socket(?Request $request = null): ?string
    {
        if (! $request && ! $this->app->bound('request')) {
            return null;
        }

        /** @var Request $request */
        $request = $request ?: $this->app->make('request');

        return $request->header('X-Socket-ID');
    }

    /**
     * Begin sending an anonymous broadcast to the given channels.
     */
    public function on(array|Channel|string $channels): AnonymousEvent
    {
        return new AnonymousEvent($channels);
    }

    /**
     * Begin sending an anonymous broadcast to the given private channels.
     */
    public function private(string $channel): AnonymousEvent
    {
        return $this->on(new PrivateChannel($channel));
    }

    /**
     * Begin sending an anonymous broadcast to the given presence channels.
     */
    public function presence(string $channel): AnonymousEvent
    {
        return $this->on(new PresenceChannel($channel));
    }

    /**
     * Begin broadcasting an event.
     */
    public function event(mixed $event = null): PendingBroadcast
    {
        return new PendingBroadcast(
            $this->app->make('events'),
            $event,
        );
    }

    /**
     * Queue the given event for broadcast.
     *
     * @param ShouldBroadcast $event
     */
    public function queue(mixed $event): void
    {
        $immediate = $event instanceof ShouldBroadcastNow
            || (is_object($event) && method_exists($event, 'shouldBroadcastNow') && $event->shouldBroadcastNow());
        $synchronousMercure = ! $immediate
            && ! ($event->viaOutbox ?? $event instanceof ShouldQueueViaOutbox)
            && $this->broadcastsToSynchronousMercureConnections($event);

        if ($immediate || ($synchronousMercure && ! $event instanceof ShouldBeUnique && empty($event->afterCommit))) {
            $dispatch = fn () => $this->app->make(Dispatcher::class)->dispatchNow(
                new BroadcastEvent($event instanceof UnitEnum ? $event : clone $event)
            );

            $event instanceof ShouldRescue
                ? $this->rescue($dispatch)
                : $dispatch();

            return;
        }

        $queue = match (true) {
            method_exists($event, 'broadcastQueue') => $event->broadcastQueue(),
            isset($event->broadcastQueue) => $event->broadcastQueue,
            isset($event->queue) => $event->queue,
            default => null,
        };

        $queue ??= $this->getAttributeValue($event, QueueAttribute::class, 'queue')
            ?? $this->resolveQueueFromQueueRoute($event);

        $connection = $synchronousMercure
            ? 'sync'
            : ($event->connection
                ?? $this->getAttributeValue($event, ConnectionAttribute::class, 'connection')
                ?? $this->resolveConnectionFromQueueRoute($event, $queue));

        if ($connection instanceof UnitEnum) {
            $connection = (string) enum_value($connection);
        }

        $broadcastEvent = $event instanceof ShouldBeUnique
            ? new UniqueBroadcastEvent($event instanceof UnitEnum ? $event : clone $event)
            : new BroadcastEvent($event instanceof UnitEnum ? $event : clone $event);
        $broadcastEvent->connection = $connection;

        $push = $synchronousMercure
            ? fn () => $this->dispatchSynchronousBroadcast($broadcastEvent)
            : fn () => $this->app->make(Queue::class)
                ->connection($connection)
                ->pushOn($queue, $broadcastEvent);

        if ($event instanceof ShouldBeUnique) {
            $dispatch = $push;
            $push = function () use ($broadcastEvent, $dispatch): mixed {
                // Acquisition and skip listeners can fail too, so keep them inside the rescue boundary.
                if ($this->mustBeUniqueAndCannotAcquireLock($broadcastEvent)) {
                    /** @var EventDispatcher $events */
                    $events = $this->app->make('events');

                    if ($events->hasListeners(UniqueJobSkipped::class)) {
                        $events->dispatch(new UniqueJobSkipped($broadcastEvent));
                    }

                    return null;
                }

                try {
                    return $dispatch();
                } finally {
                    DispatchLockContext::release($broadcastEvent);
                }
            };
        }

        $event instanceof ShouldRescue
            ? $this->rescue($push)
            : $push();
    }

    /**
     * Publish synchronously while honoring commit timing and dispatch locks.
     */
    protected function dispatchSynchronousBroadcast(BroadcastEvent $event): void
    {
        $dispatch = fn () => $this->app->make(Dispatcher::class)->dispatchNow($event);

        if ($event->afterCommit && $this->app->bound('db.transactions')) {
            /** @var DatabaseTransactionsManager $transactions */
            $transactions = $this->app->make('db.transactions');

            if ($transactions->hasApplicableTransaction()) {
                // Direct publishing retains the event without queue serialization or model reloads.
                $release = static function () use ($event): void {
                    DispatchLockContext::claim($event);
                    DispatchLockContext::release($event);
                };
                $transactions->addCallbackForRollback(fn () => $event->event instanceof ShouldRescue
                    ? $this->rescue($release)
                    : $release());

                $publish = static function () use ($event, $dispatch): void {
                    DispatchLockContext::claim($event);

                    try {
                        $dispatch();
                    } finally {
                        DispatchLockContext::release($event);
                    }
                };
                $transactions->addCallback(fn () => $event->event instanceof ShouldRescue
                    ? $this->rescue($publish)
                    : $publish());
                DispatchLockContext::delegate($event);

                return;
            }
        }

        $dispatch();
    }

    /**
     * Get the container that owns the queue routes.
     */
    protected function queueRoutesContainer(): Container
    {
        return $this->app;
    }

    /**
     * Determine if the broadcastable event must be unique and determine if we can acquire the necessary lock.
     */
    protected function mustBeUniqueAndCannotAcquireLock(object $event): bool
    {
        return ! (new UniqueLock($this->app->make(Cache::class)))
            ->acquireForDispatch($event);
    }

    /**
     * Get a broadcaster instance by name.
     */
    public function connection(UnitEnum|string|null $name = null): Broadcaster
    {
        return $this->driver($name);
    }

    /**
     * Get a driver instance.
     */
    public function driver(UnitEnum|string|null $name = null): Broadcaster
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name = $name === null || $name === ''
            ? $this->getDefaultDriver()
            : $name;

        return $this->drivers[$name] = $this->get($name);
    }

    /**
     * Attempt to get the connection from the local cache.
     */
    protected function get(string $name): Broadcaster
    {
        return $this->drivers[$name] ?? $this->resolve($name);
    }

    /**
     * Resolve the given broadcaster with a pool proxy if needed.
     *
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    protected function resolve(string $name): Broadcaster
    {
        $config = $this->getConfig($name);

        if (is_null($config)) {
            throw new InvalidArgumentException("Broadcast connection [{$name}] is not defined.");
        }

        $constructionConfig = Arr::except($config, ['pool']);

        return in_array($config['driver'], $this->poolableDrivers, true)
            ? $this->createPoolProxy(
                $config['driver'],
                fn () => $this->doResolve(null, $constructionConfig),
                $this->poolDefinition($config['driver'], $config['pool'] ?? [], $constructionConfig),
                BroadcastPoolProxy::class,
            )
            : $this->doResolve($name, $config);
    }

    /**
     * Resolve the given broadcaster.
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    protected function doResolve(?string $name, #[SensitiveParameter] array $config): Broadcaster
    {
        if (isset($this->customCreators[$config['driver']])) {
            return $this->callCustomCreator(Arr::except($config, ['pool']));
        }

        $create = match ($config['driver']) {
            'reverb' => $this->createReverbDriver(...),
            'pusher' => $this->createPusherDriver(...),
            'ably' => $this->createAblyDriver(...),
            'mercure' => $this->createMercureDriver(...),
            'redis' => $this->createRedisDriver(...),
            'log' => $this->createLogDriver(...),
            'null' => $this->createNullDriver(...),
            default => throw new InvalidArgumentException("Driver [{$config['driver']}] is not supported. Use the exact driver name or register it with Broadcast::extend()."),
        };

        try {
            return $create($config);
        } catch (Throwable $e) {
            $resource = $name === null
                ? "driver \"{$config['driver']}\""
                : "connection \"{$name}\"";

            throw new RuntimeException(
                "Failed to create broadcaster for {$resource} with error: {$e->getMessage()}.",
                0,
                $e,
            );
        }
    }

    /**
     * Call a custom driver creator.
     *
     * @param array<string, mixed> $config
     */
    protected function callCustomCreator(#[SensitiveParameter] array $config): Broadcaster
    {
        return $this->customCreators[$config['driver']]($this->app, $config);
    }

    /**
     * Create an instance of the driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createReverbDriver(#[SensitiveParameter] array $config): Broadcaster
    {
        return $this->createPusherDriver($config);
    }

    /**
     * Create an instance of the driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createPusherDriver(#[SensitiveParameter] array $config): Broadcaster
    {
        return new PusherBroadcaster(
            $this->app,
            $this->pusher($config),
            $config['jsonp'] ?? false,
        );
    }

    /**
     * Get a Pusher instance for the given configuration.
     *
     * @param array<string, mixed> $config
     */
    public function pusher(#[SensitiveParameter] array $config): Pusher
    {
        $clientOptions = array_merge(
            [
                'connect_timeout' => 10,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
                'timeout' => 30,
            ],
            $config['client_options'] ?? [],
        );

        if (! isset($clientOptions['handler'])) {
            $handlerOptions = Arr::only($clientOptions, ['transport_sharing', 'max_host_connections', 'max_total_connections', 'max_idle_handles', 'max_idle_multi_handlers']);
            unset($clientOptions['transport_sharing'], $clientOptions['max_idle_handles'], $clientOptions['max_idle_multi_handlers']);

            if (($clientOptions['multiplex'] ?? null) === Multiplexing::NONE) {
                $handlerOptions['multiplex'] = Multiplexing::NONE;
            }

            $clientOptions['handler'] = HandlerStack::create(HandlerFactory::create($handlerOptions));
        }

        $clientOptions['telescope_tags'] = [TelescopeTag::Broadcasting, ...($clientOptions['telescope_tags'] ?? [])];
        $guzzleClient = new GuzzleClient($clientOptions);

        $pusher = new Pusher(
            $config['key'],
            $config['secret'],
            $config['app_id'],
            $config['options'] ?? [],
            $guzzleClient,
        );

        if ($config['log'] ?? false) {
            $pusher->setLogger($this->app->make(LoggerInterface::class));
        }

        return $pusher;
    }

    /**
     * Create an instance of the driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createAblyDriver(#[SensitiveParameter] array $config): Broadcaster
    {
        $ably = $this->ably($config);

        return match (true) {
            $ably instanceof AblyRest => new AblyBroadcaster($this->app, $ably),
            default => new Ably2Broadcaster($this->app, $ably),
        };
    }

    /**
     * Get an Ably instance for the given configuration.
     *
     * @param array<string, mixed> $config
     */
    public function ably(#[SensitiveParameter] array $config): AblyRest|PubSubHttpClient
    {
        return match (true) {
            class_exists(AblyServer::class) => AblyServer::createHttpClient($config),
            default => new AblyRest($config),
        };
    }

    /**
     * Create an instance of the driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createRedisDriver(#[SensitiveParameter] array $config): Broadcaster
    {
        /** @var RedisFactory $redis */
        $redis = $this->app->make('redis');
        $connectionName = $config['connection'] ?? 'default';
        $redisConfig = $this->app->make(RedisConfig::class)->connectionConfig($connectionName);

        return new RedisBroadcaster(
            $this->app,
            $redis,
            $connectionName,
            (string) ($redisConfig['options']['prefix'] ?? ''),
        );
    }

    /**
     * Create an instance of the driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createLogDriver(#[SensitiveParameter] array $config): Broadcaster
    {
        return new LogBroadcaster($this->app->make(LoggerInterface::class));
    }

    /**
     * Create an instance of the driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createNullDriver(#[SensitiveParameter] array $config): Broadcaster
    {
        return new NullBroadcaster;
    }

    /**
     * Get the connection configuration.
     *
     * @return null|array<string, mixed>
     */
    protected function getConfig(string $name): ?array
    {
        if ($name !== 'null') {
            return $this->app->make('config')->nullableArray("broadcasting.connections.{$name}", null);
        }

        return ['driver' => 'null'];
    }

    /**
     * Get the shared object-pool factory.
     */
    protected function poolFactory(): PoolFactory
    {
        return $this->app->make(PoolFactory::class);
    }

    /**
     * Get the default driver name.
     */
    public function getDefaultDriver(): string
    {
        return $this->app->make('config')->string('broadcasting.default');
    }

    /**
     * Set the default broadcast driver name.
     *
     * Mutates process-global config; per-request use races across coroutines.
     */
    #[BootOnly]
    public function setDefaultDriver(UnitEnum|string $name): void
    {
        $name = $name instanceof UnitEnum ? (string) enum_value($name) : $name;

        $this->app->make('config')->set('broadcasting.default', $name);
    }

    /**
     * Disconnect the given driver and remove it from the local cache.
     *
     * Use this to recover broken pooled resources. Mercure and explicitly
     * pooled drivers also close their shared pools. Other connections sharing
     * a pool acquire a fresh one on their next operation.
     */
    public function purge(UnitEnum|string|null $name = null): void
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name ??= $this->getDefaultDriver();
        $driver = $this->drivers[$name] ?? null;

        unset($this->drivers[$name]);

        if ($driver !== null) {
            if ($driver instanceof BroadcastPoolProxy) {
                $driver->invalidatePool();
            } elseif ($driver instanceof MercureBroadcaster && $driver->getHub() instanceof InvalidatesPool) {
                $driver->getHub()->invalidatePool();
            }

            return;
        }

        $config = $this->getConfig($name);

        if (is_null($config)) {
            return;
        }

        if (in_array($config['driver'], $this->poolableDrivers, true)) {
            $definition = $this->poolDefinition(
                $config['driver'],
                $config['pool'] ?? [],
                Arr::except($config, ['pool']),
            );
        } elseif ($config['driver'] === 'mercure' && ! isset($this->customCreators['mercure'])) {
            $definition = $this->mercurePoolDefinition($config);
        } else {
            return;
        }

        $this->poolFactory()->purge($definition->identity);
    }

    /**
     * Register a custom driver creator Closure.
     *
     * Anonymous closures run in this manager's class scope; non-static closures
     * also receive the manager as $this.
     *
     * The callback persists in the singleton's customCreators array for the
     * worker lifetime and applies to every subsequent broadcaster resolution.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $driver, Closure $callback): static
    {
        try {
            $callback = $this->bindCallbackToSelf($callback)
                ?? throw new RuntimeException('Unable to bind custom driver callback');
        } catch (ReflectionException $e) {
            throw new RuntimeException('Unable to bind custom driver callback', previous: $e);
        }

        $this->customCreators[$driver] = $callback;

        return $this;
    }

    /**
     * Execute the given callback using "rescue" if possible.
     */
    protected function rescue(Closure $callback): mixed
    {
        return rescue($callback);
    }

    /**
     * Get the application instance used by the manager.
     */
    public function getApplication(): Container
    {
        return $this->app;
    }

    /**
     * Set the application instance used by the manager.
     *
     * Swaps the singleton's container reference; per-request use races
     * across coroutines and breaks every concurrent request resolving
     * broadcasters through this manager.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setApplication(Container $app): static
    {
        $this->app = $app;

        return $this;
    }

    /**
     * Forget all of the resolved driver instances.
     *
     * This is cache-only: pooled broadcasters remain shared resources
     * until purged or reclaimed by their idle TTL.
     *
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetDrivers(): static
    {
        $this->drivers = [];

        return $this;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$defaultRouteMiddleware = [];
        BaseBroadcaster::flushState();
    }

    /**
     * Dynamically call the default driver instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->driver()->{$method}(...$parameters);
    }
}
