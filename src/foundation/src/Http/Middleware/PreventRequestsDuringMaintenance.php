<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Http\Middleware;

use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Http\MaintenanceModeBypassCookie;
use Hypervel\Foundation\Http\Middleware\Concerns\ExcludesPaths;
use Hypervel\Foundation\WorkerCachedMaintenanceMode;
use Hypervel\Http\Request;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function array_merge;
use function array_unique;
use function array_values;
use function hash_equals;
use function is_string;
use function trim;

class PreventRequestsDuringMaintenance
{
    use ExcludesPaths;

    /**
     * The URIs that should be excluded.
     *
     * @var array<int, string>
     */
    protected array $except = [];

    /**
     * The URIs that should be accessible during maintenance.
     *
     * @var array<int, string>
     */
    protected static array $neverPrevent = [];

    /**
     * Create a new middleware instance.
     */
    public function __construct(
        protected Application $app
    ) {
    }

    /**
     * Handle an incoming request.
     *
     * @throws HttpException
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $maintenance = $this->app->maintenanceMode();

        // Unlike Laravel, a worker that already knows the application is up skips matching the excluded
        // paths. Only its cached answer is asked: an excluded path is still served without reading the
        // driver, so a health check keeps answering while the maintenance store is unreachable.
        if ($maintenance::class === WorkerCachedMaintenanceMode::class && $maintenance->isKnownInactive()) {
            return $next($request);
        }

        if ($this->inExceptArray($request)) {
            return $next($request);
        }

        if (! $maintenance->active()) {
            return $next($request);
        }

        $data = $maintenance->data();

        // Maintenance may end between reads; an empty payload alone does not mean it ended.
        if ($data === [] && ! $maintenance->active()) {
            return $next($request);
        }

        if (is_string($data['secret'] ?? null) && hash_equals($data['secret'], $request->path())) {
            return $this->bypassResponse($data['secret']);
        }

        if ($this->hasValidBypassCookie($request, $data)) {
            return $next($request);
        }

        if (isset($data['redirect']) && ! $request->expectsJson()) {
            $path = $data['redirect'] === '/'
                ? $data['redirect']
                : trim($data['redirect'], '/');

            if ($request->path() !== $path) {
                return redirect($path);
            }
        }

        if (isset($data['template']) && ! $request->expectsJson()) {
            return response(
                $data['template'],
                $data['status'] ?? 503,
                $this->getHeaders($data)
            );
        }

        throw new HttpException(
            $data['status'] ?? 503,
            'Service Unavailable',
            null,
            $this->getHeaders($data)
        );
    }

    /**
     * Determine if the incoming request has a maintenance mode bypass cookie.
     *
     * @param array<array-key, mixed> $data
     */
    protected function hasValidBypassCookie(Request $request, array $data): bool
    {
        return isset($data['secret'])
                && is_string($cookie = $request->cookie('hypervel_maintenance'))
                && $cookie !== ''
                && MaintenanceModeBypassCookie::isValid(
                    $cookie,
                    $data['secret']
                );
    }

    /**
     * Redirect the user to their intended destination with a maintenance mode bypass cookie.
     */
    protected function bypassResponse(string $secret): mixed
    {
        return redirect()->intended('/')->withCookie(
            MaintenanceModeBypassCookie::create($secret)
        );
    }

    /**
     * Get the headers that should be sent with the response.
     *
     * @param array<array-key, mixed> $data
     * @return array<string, mixed>
     */
    protected function getHeaders(array $data): array
    {
        $headers = isset($data['retry']) ? ['Retry-After' => $data['retry']] : [];

        if (isset($data['refresh'])) {
            $headers['Refresh'] = $data['refresh'];
        }

        return $headers;
    }

    /**
     * Get the URIs that should be excluded.
     *
     * @return array<int, string>
     */
    public function getExcludedPaths(): array
    {
        return array_merge($this->except, static::$neverPrevent);
    }

    /**
     * Indicate that the given URIs should always be accessible.
     *
     * The list persists in a static property for the worker lifetime and
     * applies to every subsequent request.
     *
     * @param array<int, string>|string $uris
     */
    #[BootOnly]
    public static function except(array|string $uris): void
    {
        static::$neverPrevent = array_values(array_unique(
            array_merge(static::$neverPrevent, Arr::wrap($uris))
        ));
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$neverPrevent = [];
    }
}
