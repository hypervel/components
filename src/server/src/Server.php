<?php

declare(strict_types=1);

namespace Hypervel\Server;

use Closure;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Server\BootstrapsForServer;
use Hypervel\Core\Bootstrap;
use Hypervel\Core\Events\BeforeMainServerStart;
use Hypervel\Core\Events\BeforeServerFork;
use Hypervel\Core\Events\BeforeServerStart;
use Hypervel\Server\Exceptions\InvalidArgumentException;
use Hypervel\Server\Exceptions\ServerException;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\FailureReporter;
use Psr\Log\LoggerInterface;
use Swoole\Coroutine\CanceledException;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Http\Server as SwooleHttpServer;
use Swoole\Server as SwooleServer;
use Swoole\Server\Port as SwoolePort;
use Swoole\WebSocket\Server as SwooleWebSocketServer;
use Throwable;

use function array_key_exists;
use function array_map;
use function array_merge;
use function array_replace;
use function array_values;
use function current;
use function in_array;
use function is_array;
use function method_exists;
use function sprintf;
use function usort;

class Server implements ServerInterface
{
    protected SwooleServer $server;

    /** @var array<string, string> */
    protected array $onRequestCallbacks = [];

    /** @var array<string, Closure> */
    protected array $primaryResponseCallbacks = [];

    public function __construct(protected Container $container, protected LoggerInterface $logger, protected Dispatcher $eventDispatcher)
    {
    }

    /**
     * Initialize the server with the given configuration.
     *
     * Mutates the underlying Swoole server and registered callbacks; runtime
     * use races with active workers and request handling.
     */
    #[BootOnly]
    public function init(ServerConfig $config): ServerInterface
    {
        $this->initServers($config);

        return $this;
    }

    /**
     * Start the server.
     */
    public function start(): void
    {
        $server = $this->getServer();

        if ($this->eventDispatcher->hasListeners(BeforeServerFork::class)) {
            $this->eventDispatcher->dispatch(new BeforeServerFork($server));
        }

        if ($server->start() === false) {
            throw new ServerException('Failed to start the Swoole server.');
        }
    }

    /**
     * Get the underlying Swoole server instance.
     */
    public function getServer(): SwooleServer
    {
        return $this->server;
    }

    /**
     * Initialize all server ports from the configuration.
     *
     * Mutates the underlying Swoole server and the process-wide server
     * registry; runtime use races with active workers and request handling.
     */
    #[BootOnly]
    protected function initServers(ServerConfig $config): void
    {
        $servers = $this->sortServers($config->getServers());

        foreach ($servers as $server) {
            $name = $server->getName();
            $type = $server->getType();
            $host = $server->getHost();
            $port = $server->getPort();
            $sockType = $server->getSockType();
            $callbacks = $server->getCallbacks();

            if (! isset($this->server)) {
                $this->server = $this->makeServer($type, $host, $port, $config->getMode(), $sockType);
                $callbacks = array_replace($this->defaultCallbacks(), $config->getCallbacks(), $callbacks);
                if ($this->server->set(array_replace($config->getSettings(), $server->getSettings())) === false) {
                    throw new ServerException("Failed to configure server [{$name}].");
                }
                $this->registerSwooleEvents($this->server, $callbacks, $name);
                // @phpstan-ignore argument.type (a created server has its primary port)
                ServerManager::add($name, [$type, current($this->server->ports)]);

                // Trigger BeforeMainServerStart event, this event only triggers once before main server start.
                if ($this->eventDispatcher->hasListeners(BeforeMainServerStart::class)) {
                    $this->eventDispatcher->dispatch(new BeforeMainServerStart($this->server, $config->toArray()));
                }
            } else {
                $slaveServer = $this->server->addlistener($host, $port, $sockType);
                if ($slaveServer === false) {
                    throw new ServerException("Failed to listen on server port [{$host}:{$port}].");
                }
                $settings = array_replace($config->getSettings(), $server->getSettings());
                if ($slaveServer->set($settings) === false) {
                    throw new ServerException("Failed to configure server [{$name}].");
                }
                $this->registerSwooleEvents($slaveServer, $callbacks, $name);
                ServerManager::add($name, [$type, $slaveServer]);
            }

            // Trigger beforeStart event.
            if (isset($callbacks[Event::ON_BEFORE_START])) {
                $beforeStart = $callbacks[Event::ON_BEFORE_START];
                if ($beforeStart instanceof Closure) {
                    $beforeStart();
                } else {
                    [$class, $method] = $beforeStart;
                    if ($this->container->has($class)) {
                        $this->container->make($class)->{$method}();
                    }
                }
            }

            // Trigger BeforeServerStart event.
            if ($this->eventDispatcher->hasListeners(BeforeServerStart::class)) {
                $this->eventDispatcher->dispatch(new BeforeServerStart($name));
            }
        }
    }

    /**
     * Sort servers so websocket/http servers are initialized first.
     *
     * @param Port[] $servers
     * @return Port[]
     */
    protected function sortServers(array $servers): array
    {
        $prioritizedServers = [];

        foreach (array_values($servers) as $index => $server) {
            $priority = match ($server->getType()) {
                ServerInterface::SERVER_WEBSOCKET => 0,
                ServerInterface::SERVER_HTTP => 1,
                default => 2,
            };

            $prioritizedServers[] = [$priority, $index, $server];
        }

        usort(
            $prioritizedServers,
            static fn (array $left, array $right): int => [$left[0], $left[1]] <=> [$right[0], $right[1]],
        );

        return array_map(
            static fn (array $prioritizedServer): Port => $prioritizedServer[2],
            $prioritizedServers,
        );
    }

    /**
     * Create the appropriate Swoole server instance based on type.
     */
    protected function makeServer(int $type, string $host, int $port, int $mode, int $sockType): SwooleServer
    {
        switch ($type) {
            case ServerInterface::SERVER_HTTP:
                return new SwooleHttpServer($host, $port, $mode, $sockType);
            case ServerInterface::SERVER_WEBSOCKET:
                return new SwooleWebSocketServer($host, $port, $mode, $sockType);
            case ServerInterface::SERVER_BASE:
                return new SwooleServer($host, $port, $mode, $sockType);
        }

        throw new InvalidArgumentException('Server type is invalid.');
    }

    /**
     * Register Swoole event callbacks on the server or port.
     *
     * @param array<string, array{string, string}|Closure> $events
     */
    protected function registerSwooleEvents(SwoolePort|SwooleServer $server, array $events, string $serverName): void
    {
        if ($server instanceof SwoolePort) {
            // Resolve Swoole's primary-listener fallback before wrapping for this listener.
            // Close must follow response inheritance to preserve application cleanup.
            $events += $this->primaryResponseCallbacks;
        }

        $mainServer = $server instanceof SwooleServer ? $server : $this->getServer();
        $settings = $mainServer->setting ?? [];
        // These dispatch modes keep connection events in the response's worker.
        $cancelResponses = (isset($events[Event::ON_REQUEST]) || isset($events[Event::ON_HANDSHAKE]))
            && ($settings['enable_coroutine'] ?? true)
            && ($mainServer->mode === SWOOLE_BASE
                || ($mainServer->mode === SWOOLE_PROCESS && in_array((int) ($settings['dispatch_mode'] ?? 2), [2, 4, 8], true)));

        foreach ($events as $event => $callback) {
            if (! Event::isSwooleEvent($event)) {
                continue;
            }
            if (is_array($callback)) {
                [$className, $method] = $callback;
                if (array_key_exists($className . $method, $this->onRequestCallbacks)) {
                    $this->logger->warning(sprintf('%s will be replaced by %s. Each server should have its own onRequest callback. Please check your configs.', $this->onRequestCallbacks[$className . $method], $serverName));
                }

                $this->onRequestCallbacks[$className . $method] = $serverName;
                $class = $this->container->make($className);
                if (method_exists($class, 'setServerName')) {
                    // Override the server name.
                    // @phpstan-ignore method.nonObject (the container built the configured class)
                    $class->setServerName($serverName);
                }
                if ($class instanceof BootstrapsForServer) {
                    $class->bootstrapForServer($serverName);
                }
                // @phpstan-ignore argument.type (a configured class and method pair is called on that instance)
                $callback = Closure::fromCallable([$class, $method]);
            }

            if ($server instanceof SwooleServer
                && in_array($event, [Event::ON_REQUEST, Event::ON_HANDSHAKE, Event::ON_CLOSE], true)) {
                $this->primaryResponseCallbacks[$event] = $callback;
            }

            if ($cancelResponses && $event === Event::ON_CLOSE) {
                $callback = static function (SwooleServer $server, int $connection, int $reactor) use ($callback): void {
                    try {
                        ResponseCancellation::cancel($connection);
                    } finally {
                        $callback($server, $connection, $reactor);
                    }
                };
            }

            if ($event === Event::ON_REQUEST || $event === Event::ON_HANDSHAKE) {
                $callback = $this->guardResponseCallback($callback, (bool) $server->ssl);
            }

            // Failures while receiving another worker's output must not kill a healthy
            // serving worker. Task, startup, and teardown callbacks remain fail-fast.
            if ($event === Event::ON_PIPE_MESSAGE || $event === Event::ON_FINISH) {
                $callback = $this->guardWorkerDeliveryCallback($callback);
            }

            if ($server->on($event, $callback) === false) {
                throw new ServerException("Failed to register event [{$event}] on server [{$serverName}].");
            }
        }

        if ($cancelResponses && ! isset($events[Event::ON_CLOSE])) {
            $registered = $server->on(Event::ON_CLOSE, static function (SwooleServer $server, int $connection): void {
                ResponseCancellation::cancel($connection);
            });

            if ($registered === false) {
                throw new ServerException('Failed to register event [' . Event::ON_CLOSE . "] on server [{$serverName}].");
            }
        }
    }

    /**
     * Guard a native response callback from escaping its transport boundary.
     */
    protected function guardResponseCallback(callable $callback, bool $secure): Closure
    {
        return function (SwooleRequest $request, SwooleResponse $response) use ($callback, $secure): void {
            try {
                // Swoole omits the scheme even when the receiving listener uses TLS.
                if ($secure) {
                    $request->server['https'] = 'on';
                }

                $callback($request, $response);
            } catch (Throwable $throwable) {
                // @phpstan-ignore hypervel.cancellation.exactType (a direct cancellation is never reported; a failure carrying it is reported)
                if (! $throwable instanceof CanceledException) {
                    $this->reportCallbackFailure($throwable);
                }

                try {
                    if ($response->isWritable()) {
                        // Swoole answers 200 by default, which would report this failure as a success.
                        $response->status(500);
                        $response->end();
                    }
                } catch (Throwable) {
                }
            }
        };
    }

    /**
     * Guard an inter-worker delivery callback from escaping its transport boundary.
     *
     * The source ID is the sending worker ID for pipe messages and the task ID
     * for task results.
     */
    protected function guardWorkerDeliveryCallback(callable $callback): Closure
    {
        return function (SwooleServer $server, int $sourceId, mixed $data) use ($callback): void {
            try {
                $callback($server, $sourceId, $data);
            } catch (CanceledException) {
            } catch (Throwable $throwable) {
                $this->reportCallbackFailure($throwable);
            }
        };
    }

    /**
     * Report a callback failure without escaping the native boundary.
     */
    protected function reportCallbackFailure(Throwable $throwable): void
    {
        try {
            $this->container->make(ExceptionHandler::class)->report($throwable);
        } catch (Throwable $reportingFailure) {
            FailureReporter::log($throwable, $reportingFailure);
        }
    }

    /**
     * Get the default server callbacks for the bootstrap lifecycle.
     *
     * @return array<string, array{class-string, string}>
     */
    protected function defaultCallbacks(): array
    {
        $callbacks = [
            Event::ON_MANAGER_START => [Bootstrap\ManagerStartCallback::class, 'onManagerStart'],
            Event::ON_WORKER_START => [Bootstrap\WorkerStartCallback::class, 'onWorkerStart'],
            Event::ON_WORKER_STOP => [Bootstrap\WorkerStopCallback::class, 'onWorkerStop'],
            Event::ON_WORKER_EXIT => [Bootstrap\WorkerExitCallback::class, 'onWorkerExit'],
        ];

        if ($this->server->mode === SWOOLE_BASE) {
            return $callbacks;
        }

        return array_merge([
            Event::ON_START => [Bootstrap\StartCallback::class, 'onStart'],
        ], $callbacks);
    }
}
