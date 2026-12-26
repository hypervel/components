<?php

declare(strict_types=1);

namespace Hypervel\WebSocketServer;

use Hypervel\Container\Container as BaseContainer;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcherContract;
use Hypervel\Contracts\Http\Kernel as KernelContract;
use Hypervel\Contracts\Log\StdoutLoggerInterface;
use Hypervel\Contracts\Server\BootstrapsForServer;
use Hypervel\Contracts\Server\OnCloseInterface;
use Hypervel\Contracts\Server\OnHandshakeInterface;
use Hypervel\Contracts\Server\OnMessageInterface;
use Hypervel\Contracts\Server\OnOpenInterface;
use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\CoordinatorManager;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Http\FdGetter;
use Hypervel\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Hypervel\Http\Request as HttpRequest;
use Hypervel\HttpServer\Events\RequestCanceled;
use Hypervel\HttpServer\Events\RequestHandled;
use Hypervel\HttpServer\Events\RequestReceived;
use Hypervel\HttpServer\Events\ResponseSent;
use Hypervel\HttpServer\RequestBridge;
use Hypervel\HttpServer\ResponseBridge;
use Hypervel\Routing\Pipeline;
use Hypervel\Routing\Router;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Defer\DeferredCallback;
use Hypervel\Support\Defer\DeferredCallbackCollection;
use Hypervel\Support\FailureReporter;
use Hypervel\Support\SafeCaller;
use Hypervel\WebSocketServer\Collector\FdCollector;
use Hypervel\WebSocketServer\Context as WebSocketContext;
use Hypervel\WebSocketServer\Events\ConnectionClosed;
use Hypervel\WebSocketServer\Events\ConnectionClosing;
use Hypervel\WebSocketServer\Events\ConnectionOpened;
use Hypervel\WebSocketServer\Events\ConnectionOpening;
use Hypervel\WebSocketServer\Events\MessageHandled;
use Hypervel\WebSocketServer\Events\MessageReceived;
use Hypervel\WebSocketServer\Exceptions\Handler\WebSocketExceptionHandler;
use Hypervel\WebSocketServer\Exceptions\WebSocketHandshakeException;
use Swoole\Coroutine\CanceledException;
use Swoole\Http\Request;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Server as SwooleServer;
use Swoole\WebSocket\Frame;
use Swoole\WebSocket\Server as WebSocketServer;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

use function array_filter;
use function array_values;
use function class_exists;
use function error_log;
use function explode;
use function Hypervel\Support\throw_with_previous;
use function is_string;
use function method_exists;
use function sprintf;

class Server implements BootstrapsForServer, OnHandshakeInterface, OnCloseInterface, OnMessageInterface
{
    protected HandshakeHandler $handshakeHandler;

    protected ?EventDispatcherContract $event = null;

    protected StdoutLoggerInterface $logger;

    protected string $serverName = 'websocket';

    public function __construct(
        protected Container $container,
    ) {
        $this->logger = $container->make(StdoutLoggerInterface::class);

        if ($this->container->bound('events')) {
            $this->event = $this->container->make('events');
        }
    }

    /**
     * Bootstrap the application and initialize WebSocket components.
     *
     * Called by the server boot process (Server\Server::registerSwooleEvents)
     * before $server->start(). Resolves the HTTP Kernel to ensure the
     * application is bootstrapped (routes compiled, middleware synced) even
     * in WS-only setups where HttpServer\Server may not be present.
     * The hasBeenBootstrapped() guard makes this idempotent.
     */
    public function bootstrapForServer(string $serverName): void
    {
        $this->serverName = $serverName;

        $kernel = $this->container->make(KernelContract::class);
        $kernel->bootstrap();

        // Compile routes and pre-warm all static caches. WS handshake
        // routes through the Router, so this benefits WS performance too.
        // Idempotent if HTTP server already ran.
        $this->getRouter()->compileAndWarm();

        $this->handshakeHandler = new HandshakeHandler($this->container);
    }

    /**
     * Handle the WebSocket handshake request.
     *
     * Converts the Swoole request to HttpFoundation, validates the WebSocket
     * security key and version, dispatches through the Router for route
     * matching and middleware execution, then builds the 101 Switching
     * Protocols response.
     */
    public function onHandshake(Request $request, SwooleResponse $response): void
    {
        $committed = false;
        $fd = null;
        $httpRequest = null;
        $handshake = null;
        $observedException = null;
        $terminalException = null;
        $httpResponse = null;
        $responseSent = false;
        $globalMiddleware = [];

        try {
            try {
                CoordinatorManager::until(Constants::WORKER_START)->yield();
                $fd = $this->getFd($response);
                CoroutineContext::set(WebSocketContext::FD, $fd);

                // Create HttpFoundation request and seed contexts.
                // RequestContext is needed for request() helper and container resolution.
                $httpRequest = RequestBridge::createFromSwoole($request);
                RequestContext::set($httpRequest);

                if ($this->event?->hasListeners(ConnectionOpening::class)) {
                    $this->event->dispatch(new ConnectionOpening($fd, $httpRequest, $this->serverName));
                }

                if ($this->event?->hasListeners(RequestReceived::class)) {
                    $this->event->dispatch(new RequestReceived(
                        request: $httpRequest,
                        server: $this->serverName,
                    ));
                }

                $this->logger->debug(sprintf('WebSocket: fd[%d] start a handshake request.', $fd));

                // Validate sec-websocket-key and sec-websocket-version before routing
                $key = $httpRequest->headers->get(Security::SEC_WEBSOCKET_KEY);
                $security = $this->container->make(Security::class);
                if (! $key || $security->isInvalidSecurityKey($key)) {
                    throw new WebSocketHandshakeException('sec-websocket-key is invalid!');
                }

                if ($httpRequest->headers->get(Security::SEC_WEBSOCKET_VERSION) !== Security::VERSION) {
                    throw new HttpException(Response::HTTP_UPGRADE_REQUIRED, 'sec-websocket-version is unsupported!', headers: [
                        'Upgrade' => 'websocket',
                        'Connection' => 'Upgrade',
                        'Sec-WebSocket-Version' => Security::VERSION,
                    ]);
                }

                // Route matching + middleware via Router.
                // dispatchToCallback() performs the full Router context lifecycle
                // (findRoute, context setup, RouteMatched event, middleware pipeline)
                // but calls our handshake handler instead of the route's controller.
                $dispatch = function (HttpRequest $httpRequest): Response {
                    // A global middleware may pass on a different request, as it may to the HTTP kernel.
                    RequestContext::set($httpRequest);

                    return $this->getRouter()->dispatchToCallback(
                        $httpRequest,
                        fn (HttpRequest $httpRequest) => $this->handshakeHandler->handleHandshake($httpRequest)
                    );
                };

                // A handshake is an HTTP request, so the application's global middleware applies to it,
                // in the same pipeline the HTTP kernel uses.
                $globalMiddleware = $this->shouldSkipMiddleware() ? [] : $this->getGlobalMiddleware();

                $httpResponse = $globalMiddleware === []
                    ? $dispatch($httpRequest)
                    : (new Pipeline($this->container))
                        ->send($httpRequest)
                        ->through($globalMiddleware)
                        ->then($dispatch);

                if ($httpResponse->getStatusCode() === Response::HTTP_SWITCHING_PROTOCOLS) {
                    /** @var class-string $class */
                    // @phpstan-ignore method.nonObject (the handshake matched a route)
                    $class = $this->getRouter()->current()->getControllerClass();
                    $instance = $this->container->make($class);
                    $server = $this->getServer();
                    $handshake = [$fd, $class, $instance, $server];
                }
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    throw $throwable;
                }

                $observedException = $throwable;
                $httpResponse = $this->container->make(SafeCaller::class)->call(
                    fn () => $this->handleException($throwable),
                    static fn () => new Response(
                        Response::$statusTexts[Response::HTTP_INTERNAL_SERVER_ERROR],
                        Response::HTTP_INTERNAL_SERVER_ERROR
                    )
                );
            }

            if ($httpRequest !== null) {
                try {
                    if ($this->event?->hasListeners(RequestHandled::class)) {
                        $this->event->dispatch(new RequestHandled(
                            request: $httpRequest,
                            response: $httpResponse,
                            exception: $observedException,
                            server: $this->serverName,
                        ));
                    }
                } catch (Throwable $throwable) {
                    if (Coroutine::causedByCancellation($throwable)) {
                        throw $throwable;
                    }

                    $terminalException = $throwable;
                }
            }

            try {
                ResponseBridge::send($httpResponse, $response, protocol: 'HTTP/1.1', request: $httpRequest);
            } catch (Throwable $throwable) {
                if (($cancellation = FailureReporter::capture($terminalException, $throwable)) !== null) {
                    throw $cancellation;
                }
            }

            $responseSent = true;

            if ($httpRequest !== null) {
                try {
                    if ($this->event?->hasListeners(ResponseSent::class)) {
                        $this->event->dispatch(new ResponseSent(
                            request: $httpRequest,
                            response: $httpResponse,
                            exception: $observedException ?? $terminalException,
                            server: $this->serverName,
                        ));
                    }
                } catch (Throwable $throwable) {
                    if (($cancellation = FailureReporter::capture($terminalException, $throwable)) !== null) {
                        throw $cancellation;
                    }
                }
            }

            if ($terminalException === null && $handshake !== null) {
                [$fd, $class, $instance, $server] = $handshake;

                if ($server->isEstablished($fd)) {
                    // No yield may occur between the native liveness check and
                    // publication, or onClose could miss the committed connection.
                    $this->deferOnOpen($request, $instance, $server, $fd, $httpRequest, $httpResponse, $globalMiddleware);
                    FdCollector::set($fd, $class);
                    $committed = true;

                    return;
                }
            }

            if ($httpRequest !== null) {
                try {
                    $this->terminateMiddleware($httpRequest, $httpResponse, $globalMiddleware);
                } catch (Throwable $throwable) {
                    if (($cancellation = FailureReporter::capture($terminalException, $throwable)) !== null) {
                        throw $cancellation;
                    }
                }
            }

            $this->invokeDeferredCallbacks(
                $terminalException === null
                    && $httpResponse->getStatusCode() < Response::HTTP_BAD_REQUEST
            );

            if ($terminalException !== null) {
                throw $terminalException;
            }
        } catch (Throwable $throwable) {
            if ($httpRequest !== null && Coroutine::causedByCancellation($throwable)) {
                // The native boundary would have reported this failure if cancellation had not displaced it.
                if ($terminalException !== null) {
                    FailureReporter::report($terminalException);
                }

                throw $this->requestCanceled(
                    $httpRequest,
                    $responseSent ? $httpResponse : null,
                    $observedException ?? $terminalException,
                    $throwable,
                );
            }

            throw $throwable;
        } finally {
            if ($fd !== null && ! $committed) {
                FdCollector::del($fd);
                WebSocketContext::release($fd);
            }
        }
    }

    /**
     * Handle a WebSocket message.
     */
    public function onMessage(WebSocketServer $server, Frame $frame): void
    {
        $fd = $frame->fd;
        CoroutineContext::set(WebSocketContext::FD, $fd);

        try {
            try {
                $class = FdCollector::get($fd);
                if ($class === null) {
                    $this->logger->warning(sprintf('WebSocket: fd[%d] does not exist.', $fd));

                    return;
                }

                $instance = $this->container->make($class);
            } catch (CanceledException) {
                // Swoole 6.2 disables SW_RECOVER_CANCELED_EXCEPTION, so cancellation
                // escaping an unguarded callback coroutine terminates the worker.
                return;
            } catch (Throwable $throwable) {
                $this->reportCallbackFailure($throwable);

                return;
            }

            if (! $instance instanceof OnMessageInterface) {
                // Control frames arrive here when the application enables Swoole's open_websocket_*_frame settings.
                if ($frame->opcode >= WEBSOCKET_OPCODE_CLOSE) {
                    return;
                }

                try {
                    // Closing once stops a client from making the worker handle frames no code accepts.
                    $server->disconnect($fd, WEBSOCKET_CLOSE_DATA_ERROR, 'This endpoint does not accept messages.');
                } catch (CanceledException) {
                    return;
                } catch (Throwable $throwable) {
                    $this->reportCallbackFailure($throwable);
                }

                return;
            }

            $exception = null;

            try {
                if ($this->event?->hasListeners(MessageReceived::class)) {
                    $this->event->dispatch(new MessageReceived($fd, $frame, $this->serverName));
                }
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    $this->messageCanceled($fd, $frame, $throwable);

                    return;
                }

                $exception = $throwable;
                $this->reportCallbackFailure($throwable);
            }

            try {
                $instance->onMessage($server, $frame);
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    $this->messageCanceled($fd, $frame, $throwable, $exception);

                    return;
                }

                $exception ??= $throwable;
                $this->reportCallbackFailure($throwable);
            }

            try {
                if ($this->event?->hasListeners(MessageHandled::class)) {
                    $this->event->dispatch(new MessageHandled($fd, $frame, $this->serverName, $exception));
                }
            } catch (Throwable $throwable) {
                $this->reportCallbackFailure($throwable);

                // Completion is already published; cancellation only skips the deferred callbacks.
                if (Coroutine::causedByCancellation($throwable)) {
                    return;
                }

                $exception ??= $throwable;
            }

            $this->invokeDeferredCallbacks($exception === null);
        } finally {
            // The connection may have closed while this callback was suspended,
            // so anything it wrote afterward would otherwise never be released.
            if (! FdCollector::has($fd)) {
                WebSocketContext::release($fd);
            }
        }
    }

    /**
     * Handle a WebSocket connection close.
     */
    public function onClose(SwooleServer $server, int $fd, int $reactorId): void
    {
        CoroutineContext::set(WebSocketContext::FD, $fd);
        $failed = false;

        try {
            $class = FdCollector::get($fd);
            if ($class === null) {
                return;
            }

            try {
                if ($this->event?->hasListeners(ConnectionClosing::class)) {
                    $this->event->dispatch(new ConnectionClosing($fd, $reactorId, $this->serverName));
                }
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    $this->closeCanceled($fd, $reactorId, $throwable);

                    return;
                }

                $failed = true;
                $this->reportCallbackFailure($throwable);
            }

            try {
                $this->logger->debug(sprintf('WebSocket: fd[%d] closed.', $fd));
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    $this->closeCanceled($fd, $reactorId, $throwable);

                    return;
                }

                $failed = true;
                $this->reportCallbackFailure($throwable);
            }

            try {
                $instance = $this->container->make($class);
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    $this->closeCanceled($fd, $reactorId, $throwable);

                    return;
                }

                $failed = true;
                $this->reportCallbackFailure($throwable);
                $instance = null;
            }

            if ($instance instanceof OnCloseInterface) {
                try {
                    $instance->onClose($server, $fd, $reactorId);
                } catch (Throwable $throwable) {
                    if (Coroutine::causedByCancellation($throwable)) {
                        $this->closeCanceled($fd, $reactorId, $throwable);

                        return;
                    }

                    $failed = true;
                    $this->reportCallbackFailure($throwable);
                }
            }

            try {
                if ($this->event?->hasListeners(ConnectionClosed::class)) {
                    $this->event->dispatch(new ConnectionClosed($fd, $reactorId, $this->serverName));
                }
            } catch (Throwable $throwable) {
                $this->reportCallbackFailure($throwable);

                // Completion is already published; cancellation only skips the deferred callbacks.
                if (Coroutine::causedByCancellation($throwable)) {
                    return;
                }

                $failed = true;
            }

            $this->invokeDeferredCallbacks(! $failed);
        } finally {
            FdCollector::del($fd);
            WebSocketContext::release($fd);
        }
    }

    /**
     * Handle an exception that occurred during the handshake.
     *
     * Subclasses (e.g. Foundation\Http\WebSocketKernel) override this to
     * use the application's exception handler instead of the default.
     */
    protected function handleException(Throwable $throwable): Response
    {
        try {
            $handler = $this->container->make(WebSocketExceptionHandler::class);

            return $handler->handle($throwable, new Response);
        } catch (Throwable $failure) {
            throw_with_previous($failure, $throwable);
        }
    }

    /**
     * Get the Swoole server instance.
     */
    public function getServer(): WebSocketServer
    {
        /** @var WebSocketServer */
        return $this->container->make(SwooleServer::class);
    }

    /**
     * Get the WebSocket sender instance.
     */
    public function getSender(): Sender
    {
        return $this->container->make(Sender::class);
    }

    /**
     * Get the router instance for WebSocket handshake route matching.
     *
     * Override in subclasses to use an isolated router for packages
     * that register their own server entry (e.g. Reverb).
     */
    protected function getRouter(): Router
    {
        return $this->container->make('router');
    }

    /**
     * Get the global middleware that handshakes pass through.
     *
     * Override in subclasses that serve their own port without the
     * application's global middleware (e.g. Reverb).
     *
     * @return list<string>
     */
    protected function getGlobalMiddleware(): array
    {
        // The server invokes deferred callbacks itself after onOpen, with the connection's real outcome.
        return array_values(array_filter(
            $this->container->make(KernelContract::class)->getGlobalMiddleware(),
            static fn (mixed $middleware): bool => $middleware !== InvokeDeferredCallbacks::class,
        ));
    }

    /**
     * Get the server name.
     */
    public function getServerName(): string
    {
        return $this->serverName;
    }

    /**
     * Set the server name.
     *
     * Mutates the worker-lifetime WebSocket handler before Swoole starts;
     * runtime use races across connections and changes emitted server
     * context.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setServerName(string $serverName): static
    {
        $this->serverName = $serverName;

        return $this;
    }

    /**
     * Get the file descriptor from the response.
     */
    protected function getFd(SwooleResponse $response): int
    {
        return $this->container->make(FdGetter::class)->get($response);
    }

    /**
     * Defer connection opening and cleanup until the handshake coroutine exits.
     *
     * @param list<string> $globalMiddleware the global middleware the handshake passed through
     */
    protected function deferOnOpen(
        Request $request,
        object $instance,
        WebSocketServer $server,
        int $fd,
        HttpRequest $httpRequest,
        Response $httpResponse,
        array $globalMiddleware,
    ): void {
        Coroutine::defer(function () use ($request, $instance, $server, $fd, $httpRequest, $httpResponse, $globalMiddleware): void {
            $failed = false;

            try {
                try {
                    if ($this->event?->hasListeners(ConnectionOpened::class)) {
                        $this->event->dispatch(new ConnectionOpened($fd, $request, $this->serverName));
                    }
                } catch (Throwable $throwable) {
                    if (Coroutine::causedByCancellation($throwable)) {
                        $this->openCanceled($httpRequest, $httpResponse, $throwable);

                        return;
                    }

                    $failed = true;
                    $this->reportCallbackFailure($throwable);
                }

                if ($instance instanceof OnOpenInterface) {
                    try {
                        $instance->onOpen($server, $request);
                    } catch (Throwable $throwable) {
                        if (Coroutine::causedByCancellation($throwable)) {
                            $this->openCanceled($httpRequest, $httpResponse, $throwable);

                            return;
                        }

                        $failed = true;
                        $this->reportCallbackFailure($throwable);
                    }
                }

                // Termination may yield and let onClose run, so run it after onOpen
                // has initialized the connection. Drain handshake defers afterward.
                try {
                    $this->terminateMiddleware($httpRequest, $httpResponse, $globalMiddleware);
                } catch (Throwable $throwable) {
                    if (Coroutine::causedByCancellation($throwable)) {
                        $this->openCanceled($httpRequest, $httpResponse, $throwable);

                        return;
                    }

                    $failed = true;
                    $this->reportCallbackFailure($throwable);
                }

                $this->invokeDeferredCallbacks(! $failed);
            } finally {
                // The connection may have closed while this callback was suspended,
                // so anything it wrote afterward would otherwise never be released.
                if (! FdCollector::has($fd)) {
                    WebSocketContext::release($fd);
                }
            }
        });
    }

    /**
     * Determine if middleware has been disabled for the application.
     */
    private function shouldSkipMiddleware(): bool
    {
        return $this->container->bound('middleware.disable')
            && $this->container->make('middleware.disable') === true;
    }

    /**
     * Terminate the middleware the handshake passed through.
     *
     * @param list<string> $globalMiddleware
     */
    private function terminateMiddleware(HttpRequest $request, Response $response, array $globalMiddleware): void
    {
        if ($this->shouldSkipMiddleware()) {
            return;
        }

        // A global middleware can answer or fail before a route is matched.
        $route = $request->route();
        $middlewares = [
            ...($route === null ? [] : $this->getRouter()->gatherRouteMiddleware($route)),
            ...$globalMiddleware,
        ];
        $exception = null;

        foreach ($middlewares as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            try {
                $name = explode(':', $middleware, 2)[0];

                // Do not build middleware the handshake never reached just to rule it out, since it may
                // need something only a later stage provides, such as the current user.
                if (class_exists($name)
                    && ! method_exists($name, 'terminate')
                    && ! $this->container->bound($name)
                    && ! ($this->container->isScoped($name)
                        ? $this->container->resolvedScoped($name)
                        : $this->container->resolved($name))
                ) {
                    continue;
                }

                $instance = $this->container->make($name);

                if (method_exists($instance, 'terminate')) {
                    // @phpstan-ignore method.nonObject (the container built the middleware)
                    $instance->terminate($request, $response);
                }
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    throw $throwable;
                }

                $exception ??= $throwable;
            }
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Complete a message whose handling cancellation stopped, without escaping
     * the native callback boundary.
     *
     * An earlier failure stays the message's outcome; a cleanup failure carrying
     * the cancellation is reported.
     */
    private function messageCanceled(int $fd, Frame $frame, Throwable $cancellation, ?Throwable $exception = null): void
    {
        $this->reportCallbackFailure($cancellation);

        try {
            if ($this->event?->hasListeners(MessageHandled::class)) {
                $this->event->dispatch(new MessageHandled($fd, $frame, $this->serverName, $exception ?? $cancellation));
            }
        } catch (Throwable $throwable) {
            $this->reportCallbackFailure($throwable);
        }
    }

    /**
     * Notify listeners that the connection closed although cancellation stopped
     * an earlier close step, without escaping the native callback boundary.
     */
    private function closeCanceled(int $fd, int $reactorId, Throwable $cancellation): void
    {
        $this->reportCallbackFailure($cancellation);

        try {
            if ($this->event?->hasListeners(ConnectionClosed::class)) {
                $this->event->dispatch(new ConnectionClosed($fd, $reactorId, $this->serverName));
            }
        } catch (Throwable $throwable) {
            $this->reportCallbackFailure($throwable);
        }
    }

    /**
     * Complete a handshake request whose connection opening cancellation stopped,
     * without escaping the native callback boundary.
     */
    private function openCanceled(HttpRequest $request, Response $response, Throwable $cancellation): void
    {
        $this->reportCallbackFailure($cancellation);
        $this->requestCanceled($request, $response, null, $cancellation);
    }

    /**
     * Notify listeners that cancellation stopped a handshake request's lifecycle.
     *
     * Returns the throwable to propagate, so a listener failure never replaces the cancellation.
     */
    protected function requestCanceled(
        HttpRequest $request,
        ?Response $response,
        ?Throwable $exception,
        Throwable $cancellation,
    ): Throwable {
        try {
            if ($this->event?->hasListeners(RequestCanceled::class)) {
                $this->event->dispatch(new RequestCanceled(
                    request: $request,
                    response: $response,
                    cancellation: $cancellation,
                    exception: $exception,
                    server: $this->serverName,
                ));
            }
        } catch (Throwable $throwable) {
            // The first cancellation keeps precedence; a listener failure is still reported.
            $this->reportCallbackFailure($throwable);
        }

        return $cancellation;
    }

    /**
     * Run deferred work without escaping the native callback boundary.
     */
    private function invokeDeferredCallbacks(bool $successful): void
    {
        try {
            $container = BaseContainer::getInstance();

            if ($container->resolvedScoped(DeferredCallbackCollection::class)) {
                $container->make(DeferredCallbackCollection::class)->invokeWhen(
                    fn (DeferredCallback $callback): bool => $successful || $callback->always
                );
            }
        } catch (Throwable $throwable) {
            $this->reportCallbackFailure($throwable);
        }
    }

    /**
     * Report a WebSocket callback failure without escaping the native boundary.
     *
     * A direct cancellation is control flow and is not reported; a cleanup failure carrying it is.
     */
    protected function reportCallbackFailure(Throwable $throwable): void
    {
        // @phpstan-ignore hypervel.cancellation.exactType (a direct cancellation is never reported; a failure carrying it is reported)
        if ($throwable instanceof CanceledException) {
            return;
        }

        try {
            $this->container->make(ExceptionHandlerContract::class)->report($throwable);

            return;
        } catch (Throwable) {
        }

        try {
            $this->logger->error((string) $throwable);

            return;
        } catch (Throwable) {
        }

        try {
            error_log((string) $throwable);
        } catch (Throwable) {
        }
    }
}
