<?php

declare(strict_types=1);

namespace Hypervel\Http\Middleware;

use Closure;
use Fruitcake\Cors\CorsService;
use Hypervel\Contracts\Container\Container;
use Hypervel\Http\Middleware\Concerns\MatchesRequestPaths;
use Hypervel\Http\Request;
use Hypervel\Support\Attributes\BootOnly;
use Symfony\Component\HttpFoundation\Response;

use function is_array;
use function is_string;

class HandleCors
{
    use MatchesRequestPaths;

    /**
     * The container instance.
     */
    protected Container $container;

    /**
     * The CORS configuration the worker had when the middleware was created.
     *
     * @var null|array<array-key, mixed>
     */
    protected readonly ?array $defaultConfig;

    /**
     * The CORS service for that configuration.
     */
    protected readonly ?CorsService $defaultCors;

    /**
     * The closure used to resolve CORS configuration for the current request.
     *
     * @var null|Closure(Request): array<string, mixed>
     */
    protected static ?Closure $configResolver = null;

    /**
     * All of the registered skip callbacks.
     *
     * @var array<int, Closure(Request): bool>
     */
    protected static array $skipCallbacks = [];

    /**
     * Create a new middleware instance.
     */
    public function __construct(Container $container)
    {
        $this->container = $container;

        // An application that resolves its configuration with resolveConfigUsing() may have none here.
        $this->defaultConfig = $container->make('config')->nullableArray('cors', null);
        $this->defaultCors = $this->defaultConfig === null ? null : new CorsService($this->defaultConfig);
    }

    /**
     * Handle the incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        foreach (static::$skipCallbacks as $callback) {
            if ($callback($request)) {
                return $next($request);
            }
        }

        $config = static::$configResolver !== null
            ? (static::$configResolver)($request)
            : $this->container->make('config')->array('cors');

        if (! $this->hasMatchingPath($request, $config['paths'] ?? [])) {
            return $next($request);
        }

        // Building a service normalizes every option and nothing a request does changes one, so the
        // worker's own is reused while a request resolves that same configuration. Middleware instances
        // are shared by a worker, so any other configuration gets a service of its own.
        $cors = $this->defaultCors !== null && $config === $this->defaultConfig
            ? $this->defaultCors
            : new CorsService($config);

        $response = $cors->isPreflightRequest($request)
            ? $cors->handlePreflightRequest($request)
            : $cors->addActualRequestHeaders($next($request), $request);

        if ($request->getMethod() === 'OPTIONS') {
            $cors->varyHeader($response, 'Access-Control-Request-Method');
        }

        if (static::$configResolver !== null) {
            $cors->varyHeader($response, 'Origin');
        }

        return $response;
    }

    /**
     * Get the path from the configuration to determine if the CORS service should run.
     *
     * @param array<array-key, array<int, string>|string> $paths
     */
    protected function hasMatchingPath(Request $request, array $paths): bool
    {
        return $this->requestMatchesPaths($request, $this->getPathsByHost($request->getHost(), $paths));
    }

    /**
     * Get the CORS paths for the given host.
     *
     * @param array<array-key, array<int, string>|string> $paths
     * @return array<array-key, string>
     */
    protected function getPathsByHost(string $host, array $paths): array
    {
        if (is_array($paths[$host] ?? null)) {
            return $paths[$host];
        }

        $hostless = [];

        foreach ($paths as $key => $path) {
            if (is_string($path)) {
                $hostless[$key] = $path;
            }
        }

        return $hostless;
    }

    /**
     * Register a closure that resolves CORS configuration for the current request.
     *
     * The closure receives the current request and returns the CORS options
     * array; useful for multi-tenant CORS where the config varies by host or
     * other request data. Persists for the worker lifetime.
     *
     * @param null|Closure(Request): array<string, mixed> $callback
     */
    #[BootOnly]
    public static function resolveConfigUsing(?Closure $callback): void
    {
        static::$configResolver = $callback;
    }

    /**
     * Register a callback that instructs the middleware to be skipped.
     *
     * Skip callbacks persist for the worker lifetime and run on every
     * subsequent request.
     */
    #[BootOnly]
    public static function skipWhen(Closure $callback): void
    {
        static::$skipCallbacks[] = $callback;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$configResolver = null;
        static::$skipCallbacks = [];
    }
}
