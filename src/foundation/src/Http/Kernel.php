<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Http;

use Carbon\CarbonInterval;
use Closure;
use DateTimeInterface;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Http\Kernel as KernelContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Foundation\Events\Terminating;
use Hypervel\Foundation\Http\Events\RequestHandled;
use Hypervel\Http\Request;
use Hypervel\Routing\Pipeline;
use Hypervel\Routing\Router;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\InteractsWithTime;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function array_pad;
use function array_search;
use function array_splice;
use function array_unshift;
use function class_exists;
use function count;
use function date_default_timezone_get;
use function explode;
use function Hypervel\Support\throw_with_previous;
use function in_array;
use function is_float;
use function is_string;
use function method_exists;
use function microtime;

class Kernel implements KernelContract
{
    use InteractsWithTime;

    /**
     * The application implementation.
     */
    protected Application $app;

    /**
     * The router instance.
     */
    protected Router $router;

    /**
     * The bootstrap classes for the application.
     *
     * @var string[]
     */
    protected array $bootstrappers = [
        \Hypervel\Foundation\Bootstrap\LoadEnvironmentVariables::class,
        \Hypervel\Foundation\Bootstrap\ConfigureTerminalDimensions::class,
        \Hypervel\Foundation\Bootstrap\LoadConfiguration::class,
        \Hypervel\Foundation\Bootstrap\HandleExceptions::class,
        \Hypervel\Foundation\Bootstrap\RegisterFacades::class,
        \Hypervel\Foundation\Bootstrap\RegisterProviders::class,
        \Hypervel\Di\Bootstrap\GenerateProxies::class,
        \Hypervel\Foundation\Bootstrap\BootProviders::class,
    ];

    /**
     * The application's middleware stack.
     *
     * @var array<int, class-string|string>
     */
    protected array $middleware = [];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected array $middlewareGroups = [];

    // Laravel's deprecated $routeMiddleware property is omitted; use $middlewareAliases.

    /**
     * The application's middleware aliases.
     *
     * @var array<string, Closure|string>
     */
    protected array $middlewareAliases = [];

    /**
     * All of the registered request duration handlers.
     *
     * @var array<int, array{threshold: float|int, handler: callable}>
     */
    protected array $requestLifecycleDurationHandlers = [];

    /**
     * The class name each terminable middleware resolves from, or false for one that is not terminable.
     *
     * Keyed by the middleware string as it appears in the stack, parameters
     * included. Populated on first termination and reused for the worker
     * lifetime, so repeat requests skip parsing every name, and resolving
     * middleware that turned out to have no terminate() method.
     *
     * @var array<string, false|string>
     */
    protected array $terminableMiddleware = [];

    /**
     * The global middleware stack represented by the reusable pipeline.
     *
     * @var array<int, class-string|string>
     */
    protected array $middlewarePipelineStack = [];

    /**
     * The reusable global middleware pipeline.
     *
     * The request is supplied to the compiled onion per invocation, and pipe
     * descriptors resolve middleware inside that invocation. The closure can
     * therefore be shared by concurrent requests without retaining either one.
     */
    protected ?Closure $middlewarePipeline = null;

    /**
     * Context key for the current request's start time.
     *
     * Stored per-coroutine — a singleton Kernel handles concurrent requests
     * and an instance property would be overwritten by whichever coroutine
     * called handle() most recently.
     */
    protected const string REQUEST_STARTED_AT_CONTEXT_KEY = '__http.kernel.request_started_at';

    /**
     * The priority-sorted list of middleware.
     *
     * Forces non-global middleware to always be in the given order.
     *
     * @var string[]
     */
    protected array $middlewarePriority = [
        \Hypervel\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
        \Hypervel\Cookie\Middleware\EncryptCookies::class,
        \Hypervel\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Hypervel\Session\Middleware\StartSession::class,
        \Hypervel\View\Middleware\ShareErrorsFromSession::class,
        \Hypervel\Auth\Middleware\UseGuard::class,
        \Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests::class,
        \Hypervel\Routing\Middleware\ThrottleRequests::class,
        \Hypervel\Contracts\Session\Middleware\AuthenticatesSessions::class,
        \Hypervel\Routing\Middleware\SubstituteBindings::class,
        \Hypervel\Auth\Middleware\Authorize::class,
    ];

    /**
     * Create a new HTTP kernel instance.
     */
    public function __construct(Application $app, Router $router)
    {
        $this->app = $app;
        $this->router = $router;

        $this->syncMiddlewareToRouter();
    }

    /**
     * Handle an incoming HTTP request.
     */
    public function handle(Request $request): Response
    {
        CoroutineContext::set(
            self::REQUEST_STARTED_AT_CONTEXT_KEY,
            CarbonImmutable::hasTestNow() ? CarbonImmutable::now() : microtime(true)
        );

        try {
            $request->enableHttpMethodParameterOverride();
            $response = $this->sendRequestThroughRouter($request);

            $events = $this->app->make('events');

            if ($events->hasListeners(RequestHandled::class)) {
                $events->dispatch(
                    new RequestHandled($request, $response)
                );
            }

            return $response;
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            try {
                $this->reportException($e);

                return $this->renderException($request, $e);
            } catch (Throwable $failure) {
                throw_with_previous($failure, $e);
            }
        }
    }

    /**
     * Send the given request through the middleware / router.
     */
    protected function sendRequestThroughRouter(Request $request): Response
    {
        $this->bootstrap();
        $middleware = $this->app->shouldSkipMiddleware() ? [] : $this->middleware;

        if ($middleware === []) {
            return ($this->dispatchToRouter())($request);
        }

        // Compile lazily on first use, then rebuild if middleware configuration
        // changes so the cached onion never retains a stale pipe list.
        if ($this->middlewarePipeline === null
            || $this->middlewarePipelineStack !== $middleware
        ) {
            $this->middlewarePipelineStack = $middleware;
            $this->middlewarePipeline = (new Pipeline($this->app))
                ->through($middleware)
                ->toClosure($this->dispatchToRouter());
        }

        return ($this->middlewarePipeline)($request);
    }

    /**
     * Bootstrap the application for HTTP requests.
     */
    public function bootstrap(): void
    {
        if (! $this->app->hasBeenBootstrapped()) {
            $this->app->bootstrapWith($this->bootstrappers());
        }
    }

    /**
     * Get the route dispatcher callback.
     *
     * Uses RequestContext::set() instead of Laravel's $this->app->instance('request', $request)
     * because instance() writes to process-global $instances which would race across coroutines.
     * The HttpServiceProvider's bind('request', fn () => RequestContext::get()) ensures all
     * resolution paths return the coroutine-local request.
     */
    protected function dispatchToRouter(): Closure
    {
        return function (Request $request) {
            RequestContext::set($request);

            return $this->router->dispatch($request);
        };
    }

    /**
     * Perform any final actions for the request lifecycle.
     */
    public function terminate(Request $request, Response $response): void
    {
        $exception = null;
        $cancellation = null;
        $events = $this->app->make('events');

        try {
            if ($events->hasListeners(Terminating::class)) {
                $events->dispatch(new Terminating);
            }
        } catch (Throwable $throwable) {
            if (Coroutine::causedByCancellation($throwable)) {
                $cancellation = $throwable;
            } else {
                $exception = $throwable;
            }
        }

        if ($cancellation === null) {
            try {
                $this->terminateMiddleware($request, $response);
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    $cancellation = $throwable;
                } else {
                    $exception ??= $throwable;
                }
            }
        }

        if ($cancellation === null) {
            try {
                $this->app->terminate();
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    $cancellation = $throwable;
                } else {
                    $exception ??= $throwable;
                }
            }
        }

        if ($cancellation === null) {
            try {
                if ($this->requestLifecycleDurationHandlers !== []
                    && ($requestStartedAt = $this->requestStartedAt()) !== null
                ) {
                    $requestStartedAt = $requestStartedAt->setTimezone(
                        $this->app->make('config')->string('app.timezone')
                    );
                    CoroutineContext::set(self::REQUEST_STARTED_AT_CONTEXT_KEY, $requestStartedAt);
                    $end = null;

                    foreach ($this->requestLifecycleDurationHandlers as ['threshold' => $threshold, 'handler' => $handler]) {
                        try {
                            $end ??= CarbonImmutable::now();

                            if ($requestStartedAt->diffInMilliseconds($end) > $threshold) {
                                $handler($requestStartedAt, $request, $response);
                            }
                        } catch (Throwable $throwable) {
                            if (Coroutine::causedByCancellation($throwable)) {
                                throw $throwable;
                            }

                            $exception ??= $throwable;
                        }
                    }
                }
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    $cancellation = $throwable;
                } else {
                    $exception ??= $throwable;
                }
            }
        }

        CoroutineContext::forget(self::REQUEST_STARTED_AT_CONTEXT_KEY);

        if ($cancellation !== null) {
            throw $cancellation;
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Call the terminate method on any terminable middleware.
     */
    protected function terminateMiddleware(Request $request, Response $response): void
    {
        if ($this->app->shouldSkipMiddleware()) {
            return;
        }

        $routeMiddleware = $this->gatherRouteMiddleware($request);

        if ($routeMiddleware === [] && $this->middleware === []) {
            return;
        }

        $middlewares = [...$routeMiddleware, ...$this->middleware];
        $exception = null;

        foreach ($middlewares as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            // Most middleware are not terminable, and resolving each one only to
            // find it has no terminate() is the dominant cost of this method.
            // Whether a name resolves to something terminable is fixed once
            // bindings are registered — those are boot-only — so the answer is
            // memoized and non-terminable middleware skip both the name parse
            // and the resolution on later requests. A terminable one keeps its
            // parsed name and is still resolved, so a rebound instance is used.
            $name = $this->terminableMiddleware[$middleware] ?? null;

            if ($name === false) {
                continue;
            }

            $scoped = false;

            try {
                if ($name === null) {
                    $name = $this->parseMiddleware($middleware)[0];

                    // Do not build middleware the request never reached just to rule it out, since it may need
                    // something only a later stage provides, such as the current user. This is not remembered,
                    // because an extender or binding attribute can make it terminable once it is built.
                    if (class_exists($name) && ! method_exists($name, 'terminate') && ! $this->app->bound($name)) {
                        $scoped = $this->app->isScoped($name);

                        if (! ($scoped ? $this->app->resolvedScoped($name) : $this->app->resolved($name))) {
                            continue;
                        }
                    }
                }

                $instance = $this->app->make($name);
                $terminable = method_exists($instance, 'terminate');

                // The next request may not reach a scoped middleware, so it is checked every time.
                if (! $terminable || ! $scoped) {
                    $this->terminableMiddleware[$middleware] = $terminable ? $name : false;
                }

                if ($terminable) {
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
     * Register a callback to be invoked when the request lifecycle duration exceeds a given amount of time.
     *
     * Duration handlers persist on the singleton Kernel for the worker lifetime
     * and run on every subsequent request across all coroutines.
     */
    #[BootOnly(whenShared: true)]
    public function whenRequestLifecycleIsLongerThan(CarbonInterval|DateTimeInterface|float|int $threshold, callable $handler): void
    {
        $threshold = $threshold instanceof DateTimeInterface
            ? $this->secondsUntil($threshold) * 1000
            : $threshold;

        $threshold = $threshold instanceof CarbonInterval
            ? $threshold->totalMilliseconds
            : $threshold;

        $this->requestLifecycleDurationHandlers[] = [
            'threshold' => $threshold,
            'handler' => $handler,
        ];
    }

    /**
     * Get when the kernel started handling the current request.
     */
    public function requestStartedAt(): ?CarbonImmutable
    {
        $requestStartedAt = CoroutineContext::get(self::REQUEST_STARTED_AT_CONTEXT_KEY);

        if (is_float($requestStartedAt)) {
            $requestStartedAt = CarbonImmutable::createFromTimestamp(
                $requestStartedAt,
                date_default_timezone_get()
            );
            CoroutineContext::set(self::REQUEST_STARTED_AT_CONTEXT_KEY, $requestStartedAt);
        }

        return $requestStartedAt;
    }

    /**
     * Gather the route middleware for the given request.
     *
     * @return array<int, mixed>
     */
    protected function gatherRouteMiddleware(Request $request): array
    {
        if ($route = $request->route()) {
            return $this->router->gatherRouteMiddleware($route);
        }

        return [];
    }

    /**
     * Parse a middleware string to get the name and parameters.
     *
     * @return array{string, list<string>}
     */
    protected function parseMiddleware(string $middleware): array
    {
        [$name, $parameters] = array_pad(explode(':', $middleware, 2), 2, []);

        if (is_string($parameters)) {
            $parameters = explode(',', $parameters);
        }

        return [$name, $parameters];
    }

    /**
     * Determine if the kernel has a given middleware.
     */
    public function hasMiddleware(string $middleware): bool
    {
        return in_array($middleware, $this->middleware);
    }

    /**
     * Add a new middleware to the beginning of the stack if it does not already exist.
     *
     * Middleware persists in the singleton Kernel's global stack for the worker
     * lifetime and runs on every subsequent request across all coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function prependMiddleware(string $middleware): static
    {
        if (array_search($middleware, $this->middleware) === false) {
            array_unshift($this->middleware, $middleware);
        }

        return $this;
    }

    /**
     * Add a new middleware to end of the stack if it does not already exist.
     *
     * Middleware persists in the singleton Kernel's global stack for the worker
     * lifetime and runs on every subsequent request across all coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function pushMiddleware(string $middleware): static
    {
        if (array_search($middleware, $this->middleware) === false) {
            $this->middleware[] = $middleware;
        }

        return $this;
    }

    /**
     * Prepend the given middleware to the given middleware group.
     *
     * The middleware group persists in the singleton Kernel for the worker
     * lifetime and runs on every subsequent request matching the group.
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    #[BootOnly]
    public function prependMiddlewareToGroup(string $group, string $middleware): static
    {
        if (! isset($this->middlewareGroups[$group])) {
            throw new InvalidArgumentException("The [{$group}] middleware group has not been defined.");
        }

        if (array_search($middleware, $this->middlewareGroups[$group]) === false) {
            array_unshift($this->middlewareGroups[$group], $middleware);
        }

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Append the given middleware to the given middleware group.
     *
     * The middleware group persists in the singleton Kernel for the worker
     * lifetime and runs on every subsequent request matching the group.
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    #[BootOnly]
    public function appendMiddlewareToGroup(string $group, string $middleware): static
    {
        if (! isset($this->middlewareGroups[$group])) {
            throw new InvalidArgumentException("The [{$group}] middleware group has not been defined.");
        }

        if (array_search($middleware, $this->middlewareGroups[$group]) === false) {
            $this->middlewareGroups[$group][] = $middleware;
        }

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Prepend the given middleware to the middleware priority list.
     *
     * The middleware priority list persists in the singleton Kernel for the
     * worker lifetime and affects middleware ordering for every subsequent
     * request.
     *
     * @return $this
     */
    #[BootOnly]
    public function prependToMiddlewarePriority(string $middleware): static
    {
        if (! in_array($middleware, $this->middlewarePriority)) {
            array_unshift($this->middlewarePriority, $middleware);
        }

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Append the given middleware to the middleware priority list.
     *
     * The middleware priority list persists in the singleton Kernel for the
     * worker lifetime and affects middleware ordering for every subsequent
     * request.
     *
     * @return $this
     */
    #[BootOnly]
    public function appendToMiddlewarePriority(string $middleware): static
    {
        if (! in_array($middleware, $this->middlewarePriority)) {
            $this->middlewarePriority[] = $middleware;
        }

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Add the given middleware to the middleware priority list before other middleware.
     *
     * The middleware priority list persists in the singleton Kernel for the
     * worker lifetime and affects middleware ordering for every subsequent
     * request.
     *
     * @param array<int, string>|string $before
     * @return $this
     */
    #[BootOnly]
    public function addToMiddlewarePriorityBefore(string|array $before, string $middleware): static
    {
        return $this->addToMiddlewarePriorityRelative($before, $middleware, after: false);
    }

    /**
     * Add the given middleware to the middleware priority list after other middleware.
     *
     * The middleware priority list persists in the singleton Kernel for the
     * worker lifetime and affects middleware ordering for every subsequent
     * request.
     *
     * @param array<int, string>|string $after
     * @return $this
     */
    #[BootOnly]
    public function addToMiddlewarePriorityAfter(string|array $after, string $middleware): static
    {
        return $this->addToMiddlewarePriorityRelative($after, $middleware);
    }

    /**
     * Add the given middleware to the middleware priority list relative to other middleware.
     *
     * @param array<int, string>|string $existing
     * @return $this
     */
    protected function addToMiddlewarePriorityRelative(string|array $existing, string $middleware, bool $after = true): static
    {
        if (! in_array($middleware, $this->middlewarePriority)) {
            $index = null;

            foreach ((array) $existing as $existingMiddleware) {
                if (in_array($existingMiddleware, $this->middlewarePriority)) {
                    $middlewareIndex = array_search($existingMiddleware, $this->middlewarePriority);

                    // $index is an insertion position, so a target at that position still moves it forward.
                    if ($after && ($index === null || $middlewareIndex >= $index)) {
                        $index = $middlewareIndex + 1;
                    } elseif ($after === false && ($index === null || $middlewareIndex < $index)) {
                        $index = $middlewareIndex;
                    }
                }
            }

            if ($index === null || $index === count($this->middlewarePriority)) {
                $this->middlewarePriority[] = $middleware;
            } else {
                array_splice($this->middlewarePriority, $index, 0, $middleware);
            }
        }

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Sync the current state of the middleware to the router.
     */
    protected function syncMiddlewareToRouter(): void
    {
        $this->router->middlewarePriority = $this->middlewarePriority;

        foreach ($this->middlewareGroups as $key => $middleware) {
            $this->router->middlewareGroup($key, $middleware);
        }

        foreach ($this->middlewareAliases as $key => $middleware) {
            $this->router->aliasMiddleware($key, $middleware);
        }
    }

    /**
     * Get the priority-sorted list of middleware.
     *
     * @return string[]
     */
    public function getMiddlewarePriority(): array
    {
        return $this->middlewarePriority;
    }

    /**
     * Get the bootstrap classes for the application.
     *
     * @return string[]
     */
    protected function bootstrappers(): array
    {
        return $this->bootstrappers;
    }

    /**
     * Report the exception to the exception handler.
     *
     * @param array<array-key, mixed> $context
     */
    protected function reportException(Throwable $e, array $context = []): void
    {
        $this->app->make(ExceptionHandler::class)->report($e, $context);
    }

    /**
     * Render the exception to a response.
     */
    protected function renderException(Request $request, Throwable $e): Response
    {
        return $this->app->make(ExceptionHandler::class)->render($request, $e);
    }

    /**
     * Get the application's global middleware.
     *
     * @return array<int, class-string|string>
     */
    public function getGlobalMiddleware(): array
    {
        return $this->middleware;
    }

    /**
     * Set the application's global middleware.
     *
     * Middleware persists in the singleton Kernel's global stack for the worker
     * lifetime and runs on every subsequent request across all coroutines.
     *
     * @param array<int, class-string|string> $middleware
     * @return $this
     */
    #[BootOnly]
    public function setGlobalMiddleware(array $middleware): static
    {
        $this->middleware = $middleware;

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Get the application's route middleware groups.
     *
     * @return array<string, array<int, class-string|string>>
     */
    public function getMiddlewareGroups(): array
    {
        return $this->middlewareGroups;
    }

    /**
     * Set the application's middleware groups.
     *
     * Middleware groups persist in the singleton Kernel for the worker lifetime
     * and affect every subsequent request matching those groups.
     *
     * @param array<string, array<int, class-string|string>> $groups
     * @return $this
     */
    #[BootOnly]
    public function setMiddlewareGroups(array $groups): static
    {
        $this->middlewareGroups = $groups;

        $this->syncMiddlewareToRouter();

        return $this;
    }

    // Laravel's deprecated getRouteMiddleware() alias is omitted; use getMiddlewareAliases().

    /**
     * Get the application's route middleware aliases.
     *
     * @return array<string, Closure|string>
     */
    public function getMiddlewareAliases(): array
    {
        return $this->middlewareAliases;
    }

    /**
     * Set the application's route middleware aliases.
     *
     * Middleware aliases persist in the singleton Kernel for the worker
     * lifetime and affect every subsequent request that uses them.
     *
     * @param array<string, Closure|string> $aliases
     * @return $this
     */
    #[BootOnly]
    public function setMiddlewareAliases(array $aliases): static
    {
        $this->middlewareAliases = $aliases;

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Set the application's middleware priority.
     *
     * The middleware priority list persists in the singleton Kernel for the
     * worker lifetime and affects middleware ordering for every subsequent
     * request.
     *
     * @param string[] $priority
     * @return $this
     */
    #[BootOnly]
    public function setMiddlewarePriority(array $priority): static
    {
        $this->middlewarePriority = $priority;

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Get the application instance.
     */
    public function getApplication(): Application
    {
        return $this->app;
    }

    /**
     * Set the application instance.
     *
     * Swaps the singleton Kernel's application reference; per-request use races
     * across coroutines and breaks every concurrent request the worker is
     * handling.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setApplication(Application $app): static
    {
        $this->app = $app;
        $this->terminableMiddleware = [];
        $this->middlewarePipelineStack = [];
        $this->middlewarePipeline = null;

        return $this;
    }
}
