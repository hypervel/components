<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use Carbon\CarbonInterval;
use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\ObjectPool\Factory as PoolFactory;
use Hypervel\Contracts\Queue\Factory as FactoryContract;
use Hypervel\Contracts\Queue\Job as JobContract;
use Hypervel\Contracts\Queue\Monitor as MonitorContract;
use Hypervel\Contracts\Queue\Queue as QueueContract;
use Hypervel\Events\QueuedClosure;
use Hypervel\ObjectPool\Concerns\HasPoolProxy;
use Hypervel\Queue\Connectors\BeanstalkdConnector;
use Hypervel\Queue\Connectors\ConnectorInterface;
use Hypervel\Queue\Connectors\DatabaseConnector;
use Hypervel\Queue\Connectors\FailoverConnector;
use Hypervel\Queue\Connectors\RedisConnector;
use Hypervel\Queue\Connectors\SqsConnector;
use Hypervel\Queue\Events\JobAttempted;
use Hypervel\Queue\Events\JobExceptionOccurred;
use Hypervel\Queue\Events\JobFailed;
use Hypervel\Queue\Events\JobProcessed;
use Hypervel\Queue\Events\JobProcessing;
use Hypervel\Queue\Events\Looping;
use Hypervel\Queue\Events\QueuePaused;
use Hypervel\Queue\Events\QueueResumed;
use Hypervel\Queue\Events\QueuesPaused;
use Hypervel\Queue\Events\QueuesResumed;
use Hypervel\Queue\Events\WorkerStarting;
use Hypervel\Queue\Events\WorkerStopping;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\Queue\Concerns\ResolvesQueueRoutes;
use InvalidArgumentException;
use SensitiveParameter;
use UnitEnum;

use function array_is_list;
use function array_search;
use function array_slice;
use function array_values;
use function call_user_func;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function is_array;
use function is_null;
use function is_string;

/**
 * @mixin QueueContract
 */
class QueueManager implements FactoryContract, MonitorContract
{
    use HasPoolProxy;
    use InteractsWithTime;
    use ResolvesQueueRoutes;

    /**
     * The array of resolved queue connections.
     *
     * @var array<array-key, Queue|QueuePoolProxy>
     */
    protected array $connections = [];

    /**
     * The array of resolved queue connectors.
     *
     * @var array<string, Closure>
     */
    protected array $connectors = [];

    /**
     * The array of drivers which will be wrapped as pool proxies.
     *
     * @var list<string>
     */
    protected array $poolableDrivers = ['beanstalkd', 'sqs'];

    /**
     * The pool proxy classes for drivers with supplemental queue capabilities.
     *
     * Proxy selection occurs by driver name before lazy resolution. A subclass must
     * update this map for a custom clearable driver or a non-clearable replacement
     * of a mapped built-in driver.
     *
     * @var array<string, class-string<QueuePoolProxy>>
     */
    protected array $poolProxyClasses = [
        'database' => ClearableQueuePoolProxy::class,
        'redis' => ClearableQueuePoolProxy::class,
        'sqs' => ClearableQueuePoolProxy::class,
    ];

    /**
     * Create a new queue manager instance.
     */
    public function __construct(
        protected Container $app
    ) {
    }

    /**
     * Register an event listener for the before job event.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     */
    #[BootOnly]
    public function before(array|callable|QueuedClosure|string $callback): void
    {
        $this->app->make('events')
            ->listen(JobProcessing::class, $callback);
    }

    /**
     * Register an event listener for the after job event.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     */
    #[BootOnly]
    public function after(array|callable|QueuedClosure|string $callback): void
    {
        $this->app->make('events')
            ->listen(JobProcessed::class, $callback);
    }

    /**
     * Register an event listener for the exception occurred job event.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     */
    #[BootOnly]
    public function exceptionOccurred(array|callable|QueuedClosure|string $callback): void
    {
        $this->app->make('events')
            ->listen(JobExceptionOccurred::class, $callback);
    }

    /**
     * Register an event listener for the daemon queue loop.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     */
    #[BootOnly]
    public function looping(array|callable|QueuedClosure|string $callback): void
    {
        $this->app->make('events')
            ->listen(Looping::class, $callback);
    }

    /**
     * Register an event listener for the failed job event.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     */
    #[BootOnly]
    public function failing(array|callable|QueuedClosure|string $callback): void
    {
        $this->app->make('events')
            ->listen(JobFailed::class, $callback);
    }

    /**
     * Register an event listener for the daemon queue starting.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     */
    #[BootOnly]
    public function starting(array|callable|QueuedClosure|string $callback): void
    {
        $this->app->make('events')
            ->listen(WorkerStarting::class, $callback);
    }

    /**
     * Register an event listener for the daemon queue stopping.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     */
    #[BootOnly]
    public function stopping(array|callable|QueuedClosure|string $callback): void
    {
        $this->app->make('events')
            ->listen(WorkerStopping::class, $callback);
    }

    /**
     * Register a callback to be invoked when a job runs for longer than a given amount of time.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     */
    #[BootOnly]
    public function whenJobRunsLongerThan(DateTimeInterface|CarbonInterval|float|int $threshold, callable $handler): void
    {
        $threshold = $threshold instanceof DateTimeInterface
            ? $this->secondsUntil($threshold) * 1000
            : $threshold;

        $threshold = $threshold instanceof CarbonInterval
            ? $threshold->totalMilliseconds
            : $threshold;

        $this->app->make('events')
            ->listen(JobAttempted::class, function (JobAttempted $event) use ($threshold, $handler): void {
                // Application callbacks do not run in a canceled or killed attempt.
                if (! $event->canceled && ! is_null($event->duration) && $event->duration > $threshold) {
                    $handler($event->job, $event->duration);
                }
            });
    }

    /**
     * Register the default queue route for a given class.
     *
     * The route persists on the singleton QueueRoutes registry for the worker
     * lifetime and affects every subsequent dispatch of that class.
     */
    #[BootOnly]
    public function route(array|string $class, UnitEnum|string|null $queue = null, UnitEnum|string|null $connection = null): void
    {
        $this->queueRoutes()->set($class, $queue, $connection);
    }

    /**
     * Forward the given queue to another queue and/or connection.
     *
     * Forwards persist on the singleton QueueRoutes registry for the worker
     * lifetime and affect every subsequent dispatch and queue operation.
     */
    #[BootOnly]
    public function forward(array|string|UnitEnum $queue, UnitEnum|string|null $to = null, UnitEnum|string|null $connection = null): void
    {
        $this->queueRoutes()->forward($queue, $to, $connection);
    }

    /**
     * Get the container that owns the queue routes.
     */
    protected function queueRoutesContainer(): Container
    {
        return $this->app;
    }

    /**
     * Pause a queue by its name and connection.
     */
    public function pause(UnitEnum|string $queue, UnitEnum|string|null $connection = null): void
    {
        $queue = $queue instanceof UnitEnum ? (string) enum_value($queue) : $queue;
        $connection = $this->getName($connection instanceof UnitEnum ? (string) enum_value($connection) : $connection);

        $this->app->make('cache')
            ->store()
            ->forever(Queue::protocol()->pausePrefixFor($connection) . $queue, true);

        /** @var Dispatcher $events */
        $events = $this->app->make('events');

        if ($events->hasListeners(QueuePaused::class)) {
            $events->dispatch(new QueuePaused($connection, $queue));
        }
    }

    /**
     * Pause a queue by its name and connection for a given amount of time.
     */
    public function pauseFor(UnitEnum|string $queue, DateInterval|DateTimeInterface|int $ttl, UnitEnum|string|null $connection = null): void
    {
        $queue = $queue instanceof UnitEnum ? (string) enum_value($queue) : $queue;
        $connection = $this->getName($connection instanceof UnitEnum ? (string) enum_value($connection) : $connection);

        $this->app->make('cache')
            ->store()
            ->put(Queue::protocol()->pausePrefixFor($connection) . $queue, true, $ttl);

        /** @var Dispatcher $events */
        $events = $this->app->make('events');

        if ($events->hasListeners(QueuePaused::class)) {
            $events->dispatch(new QueuePaused($connection, $queue, $ttl));
        }
    }

    /**
     * Pause job processing for all queues on all connections.
     */
    public function pauseAll(): void
    {
        $this->app->make('cache')
            ->store()
            ->forever(Queue::protocol()->allQueuesPausedKey, true);

        /** @var Dispatcher $events */
        $events = $this->app->make('events');

        if ($events->hasListeners(QueuesPaused::class)) {
            $events->dispatch(new QueuesPaused);
        }
    }

    /**
     * Resume a paused queue by its name and connection.
     */
    public function resume(UnitEnum|string $queue, UnitEnum|string|null $connection = null): void
    {
        $queue = $queue instanceof UnitEnum ? (string) enum_value($queue) : $queue;
        $connection = $this->getName($connection instanceof UnitEnum ? (string) enum_value($connection) : $connection);

        $this->app->make('cache')
            ->store()
            ->forget(Queue::protocol()->pausePrefixFor($connection) . $queue);

        /** @var Dispatcher $events */
        $events = $this->app->make('events');

        if ($events->hasListeners(QueueResumed::class)) {
            $events->dispatch(new QueueResumed($connection, $queue));
        }
    }

    /**
     * Resume job processing for all queues on all connections.
     *
     * Queues paused individually are not affected.
     */
    public function resumeAll(): void
    {
        $this->app->make('cache')
            ->store()
            ->forget(Queue::protocol()->allQueuesPausedKey);

        /** @var Dispatcher $events */
        $events = $this->app->make('events');

        if ($events->hasListeners(QueuesResumed::class)) {
            $events->dispatch(new QueuesResumed);
        }
    }

    /**
     * Determine if a queue is paused.
     */
    public function isPaused(UnitEnum|string $queue, UnitEnum|string|null $connection = null): bool
    {
        $queue = $queue instanceof UnitEnum ? (string) enum_value($queue) : $queue;
        $connection = $this->getName($connection instanceof UnitEnum ? (string) enum_value($connection) : $connection);
        $protocol = Queue::protocol();
        $cache = $this->app->make('cache')->store();

        return $cache->get($protocol->allQueuesPausedKey, false)
            || $cache->get($protocol->pausePrefixFor($connection) . $queue, false);
    }

    /**
     * Determine which of the given queues are currently paused.
     */
    public function getPausedQueues(array $queues, UnitEnum|string|null $connection = null): array
    {
        $connection = $this->getName($connection instanceof UnitEnum ? (string) enum_value($connection) : $connection);
        $protocol = Queue::protocol();
        $cache = $this->app->make('cache')->store();

        // Keep the global key separate: cluster proxies may reject cross-slot batches.
        if ($cache->get($protocol->allQueuesPausedKey, false)) {
            return array_values($queues);
        }

        // A list keeps keyed input from being read as key/default pairs.
        $prefix = $protocol->pausePrefixFor($connection);
        $keys = [];
        foreach ($queues as $queue) {
            $keys[] = $prefix . $queue;
        }

        $states = $cache->get($keys);
        $paused = [];
        $position = 0;
        foreach ($queues as $queue) {
            $key = $keys[$position++];

            if ($states[$key] ?? false) {
                $paused[] = $queue;
            }
        }

        return $paused;
    }

    /**
     * Indicate that queue workers should not poll for restart or pause signals.
     *
     * This prevents the workers from hitting the application cache to determine if they need to pause or restart.
     *
     * Mutates process-global worker flags; runtime use races across coroutines
     * and changes every concurrent worker pause or restart check.
     */
    #[BootOnly]
    public function withoutInterruptionPolling(): void
    {
        Worker::$restartable = false;
        Worker::$pausable = false;
    }

    /**
     * Determine if the driver is connected.
     */
    public function connected(UnitEnum|string|null $name = null): bool
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name = $name === null || $name === ''
            ? $this->getDefaultDriver()
            : $name;

        return isset($this->connections[$name]);
    }

    /**
     * Resolve a queue connection instance.
     */
    public function connection(UnitEnum|string|null $name = null): QueueContract
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name = $name === null || $name === ''
            ? $this->getDefaultDriver()
            : $name;

        // If the connection has not been resolved yet we will resolve it now as all
        // of the connections are resolved when they are actually needed so we do
        // not make any unnecessary connection to the various queue end-points.
        if ($queue = $this->connections[$name] ?? null) {
            return $queue;
        }

        return $this->connections[$name] = $this->resolve($name);
    }

    /**
     * Resolve a queue connection.
     *
     * @return Queue|QueuePoolProxy
     *
     * @throws InvalidArgumentException
     */
    protected function resolve(string $name): QueueContract
    {
        $config = $this->getConfig($name);

        if (is_null($config)) {
            throw new InvalidArgumentException("The [{$name}] queue connection has not been configured.");
        }

        $constructionConfig = Arr::except($config, ['pool']);
        $createCallback = function () use ($name, $config, $constructionConfig): Queue {
            $connector = $this->getConnector($config['driver']);

            if ($connector instanceof FailoverConnector) {
                $this->ensureConnectionTree($name, $constructionConfig, $config['driver']);
            }

            return $connector->connect($constructionConfig)
                ->setContainer($this->app)
                ->setConfig($constructionConfig);
        };

        if (in_array($config['driver'], $this->poolableDrivers, true)) {
            /** @var QueuePoolProxy $proxy */
            $proxy = $this->createPoolProxy(
                $config['driver'],
                $createCallback,
                $this->poolDefinition($config['driver'], $config['pool'] ?? [], $constructionConfig),
                $this->poolProxyClasses[$config['driver']] ?? QueuePoolProxy::class,
            );

            return $proxy->setConnectionName($name);
        }

        return $createCallback()->setConnectionName($name);
    }

    /**
     * @internal resolve a worker-backed job route without opening a connection
     * @param class-string $job
     * @return array{string, string}
     */
    public function resolveDurableRoute(string $job, string $defaultQueue, bool $requiresDelay): array
    {
        [$connection, $queue] = $this->queueRoutes()->destinationFor($job, $defaultQueue);
        $name = $this->getName($connection);
        $this->ensureConnectionTree($name, $this->getConfig($name), queue: $queue, requiresDelay: $requiresDelay);

        return [$name, $queue];
    }

    /**
     * Normal connection creation checks cycles without loading backup connectors.
     * A durable route must also verify every destination before accepting work.
     *
     * @param null|array<string, mixed> $config
     * @param list<string> $path
     */
    private function ensureConnectionTree(
        string $name,
        #[SensitiveParameter]
        ?array $config,
        ?string $failoverDriver = null,
        array $path = [],
        ?string $queue = null,
        bool $requiresDelay = false,
    ): void {
        if (($cycleStart = array_search($name, $path, true)) !== false) {
            $cycle = [...array_slice($path, $cycleStart), $name];
            throw new InvalidArgumentException(
                'Circular queue connection definition detected: ' . implode(' -> ', $cycle) . '.'
            );
        }

        $children = $config['connections'] ?? null;
        if ($queue === null) {
            if (($config['driver'] ?? null) !== $failoverDriver || ! is_array($children)) {
                return;
            }
        } else {
            if ($config === null) {
                throw new InvalidArgumentException("The [{$name}] queue connection has not been configured.");
            }
            if (! is_string($config['driver'] ?? null)) {
                throw new InvalidArgumentException("Queue connection [{$name}] requires a driver name.");
            }

            $connector = $this->getConnector($config['driver']);
            if (! $connector instanceof FailoverConnector) {
                $this->ensureDurableConnector($connector, $name, $queue, $config, $requiresDelay);
                return;
            }
            $queue = $this->queueRoutes()->forwardedQueueForConnection($queue, $name);
            if (! is_array($children) || $children === [] || ! array_is_list($children)) {
                throw new InvalidArgumentException("Failover queue [{$name}] requires a non-empty list of connections.");
            }
        }

        $path[] = $name;
        foreach ($children as $child) {
            $child = $child instanceof UnitEnum ? (string) enum_value($child) : $child;
            if ($child !== null && ! is_string($child)) {
                if ($queue !== null) {
                    throw new InvalidArgumentException("Failover queue [{$name}] contains an invalid connection name.");
                }

                continue;
            }

            $child = $this->getName($child);
            $this->ensureConnectionTree($child, $this->getConfig($child), $failoverDriver, $path, $queue, $requiresDelay);
        }
    }

    /** @param array<string, mixed> $config */
    private function ensureDurableConnector(
        ConnectorInterface $connector,
        string $name,
        string $queue,
        #[SensitiveParameter]
        array $config,
        bool $requiresDelay,
    ): void {
        if ($connector instanceof RedisConnector || $connector instanceof DatabaseConnector || $connector instanceof BeanstalkdConnector) {
            return;
        }

        if (! $connector instanceof SqsConnector) {
            throw new InvalidArgumentException("Queue [{$queue}] requires a durable asynchronous connection. [{$name}] uses [{$config['driver']}].");
        }

        if ($requiresDelay) {
            if ($queue === '') {
                $queue = $config['queue'] ?? null;
                if (! is_string($queue) || $queue === '') {
                    throw new InvalidArgumentException("SQS connection [{$name}] requires a non-empty default queue.");
                }
            }

            $target = $this->queueRoutes()->forwardedQueue($queue, $name);
            if (SqsQueue::isFifo($target, $config['suffix'] ?? '')) {
                throw new InvalidArgumentException("Queue [{$target}] on [{$name}] requires per-message delays. Use a standard SQS queue.");
            }
        }
    }

    /**
     * Get the connector for a given driver.
     *
     * @throws InvalidArgumentException
     */
    protected function getConnector(string $driver): ConnectorInterface
    {
        if (! isset($this->connectors[$driver])) {
            throw new InvalidArgumentException("No connector for [{$driver}].");
        }

        return call_user_func($this->connectors[$driver]);
    }

    /**
     * Add a queue connection resolver.
     *
     * The resolver persists in the singleton's connectors array for the worker
     * lifetime and applies to every subsequent connection.
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $driver, Closure $resolver): void
    {
        $this->addConnector($driver, $resolver);
    }

    /**
     * Add a queue connection resolver.
     *
     * The resolver persists in the singleton's connectors array for the worker
     * lifetime and applies to every subsequent connection.
     */
    #[BootOnly(whenShared: true)]
    public function addConnector(string $driver, Closure $resolver): void
    {
        $this->connectors[$driver] = $resolver;
    }

    /**
     * Get the queue connection configuration.
     *
     * @return null|array<string, mixed>
     */
    protected function getConfig(string $name): ?array
    {
        if ($name !== 'null') {
            return $this->app->make('config')->nullableArray("queue.connections.{$name}", null);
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
     * Get the name of the default queue connection.
     */
    public function getDefaultDriver(): string
    {
        return $this->app->make('config')->string('queue.default');
    }

    /**
     * Set the name of the default queue connection.
     *
     * Mutates process-global config; per-request use races across coroutines.
     */
    #[BootOnly]
    public function setDefaultDriver(UnitEnum|string $name): void
    {
        $name = $name instanceof UnitEnum ? (string) enum_value($name) : $name;

        $this->app->make('config')->set('queue.default', $name);
    }

    /**
     * Get the full name for the given connection.
     */
    public function getName(?string $connection = null): string
    {
        return $connection === null || $connection === ''
            ? $this->getDefaultDriver()
            : $connection;
    }

    /**
     * Disconnect a queue connection and close its shared resource pool.
     *
     * Use this to recover broken pooled resources. Other connections sharing
     * the pool transparently acquire a fresh pool on their next operation.
     */
    public function purge(UnitEnum|string|null $name = null): void
    {
        $name = $name instanceof UnitEnum ? (string) enum_value($name) : $name;
        $name = $name === null || $name === ''
            ? $this->getDefaultDriver()
            : $name;
        $connection = $this->connections[$name] ?? null;

        unset($this->connections[$name]);

        if ($connection !== null) {
            if ($connection instanceof QueuePoolProxy) {
                $connection->invalidatePool();
            }

            return;
        }

        $config = $this->getConfig($name);

        if (is_null($config) || ! in_array($config['driver'], $this->poolableDrivers, true)) {
            return;
        }

        $constructionConfig = Arr::except($config, ['pool']);
        $definition = $this->poolDefinition(
            $config['driver'],
            $config['pool'] ?? [],
            $constructionConfig,
        );

        $this->poolFactory()->purge($definition->identity);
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
     * Swaps the container reference on the singleton and on every cached
     * queue connection; per-request use races across coroutines and breaks
     * every concurrent dispatch.
     *
     * @return $this
     */
    #[TestsOnly]
    public function setApplication(Container $app): static
    {
        $this->app = $app;

        foreach ($this->connections as $name => $connection) {
            if ($connection instanceof QueuePoolProxy) {
                $connection->invalidatePool();
                unset($this->connections[$name]);

                continue;
            }

            $connection->setContainer($app);
        }

        return $this;
    }

    /**
     * Register a callback to be executed when creating job payloads.
     *
     * The callback persists in a static property for the worker lifetime
     * and runs on every subsequent payload creation across all coroutines.
     * Passing null clears the registry.
     */
    #[BootOnly]
    public function createPayloadUsing(?callable $callback): void
    {
        Queue::createPayloadUsing($callback);
    }

    /**
     * Register a callback that establishes execution context before a job attempt runs.
     *
     * The callback persists in a static property for the worker lifetime and runs
     * before JobProcessing on every job attempt across all coroutines. Passing
     * null clears the registry.
     *
     * @param null|Closure(JobContract): ?Closure $callback
     */
    #[BootOnly]
    public function establishJobContextUsing(?Closure $callback): void
    {
        Queue::establishJobContextUsing($callback);
    }

    /**
     * Register a callback used to scope unique, debounce, and overlap job locks.
     *
     * The resolver persists in a static property for the worker lifetime and runs
     * for every scoped lock key across all coroutines. Passing null clears it.
     *
     * @param null|Closure(object, ?string): ?string $resolver
     */
    #[BootOnly]
    public function resolveJobLockScopeUsing(?Closure $resolver): void
    {
        Queue::resolveJobLockScopeUsing($resolver);
    }

    /**
     * Dynamically pass calls to the default connection.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->connection()->{$method}(...$parameters);
    }
}
