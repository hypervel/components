<?php

declare(strict_types=1);

namespace Hypervel\Sanctum\Http\Middleware;

use Closure;
use Hypervel\Cookie\Middleware\AddQueuedCookiesToResponse;
use Hypervel\Cookie\Middleware\EncryptCookies;
use Hypervel\Foundation\Http\Middleware\PreventRequestForgery;
use Hypervel\Http\Request;
use Hypervel\Routing\Pipeline;
use Hypervel\Sanctum\Sanctum;
use Hypervel\Session\Middleware\StartSession;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Symfony\Component\HttpFoundation\Response;

use function array_filter;
use function array_replace;
use function array_unshift;
use function array_values;
use function in_array;
use function is_array;
use function is_null;
use function is_string;
use function trim;

class EnsureFrontendRequestsAreStateful
{
    /**
     * The closure used to determine whether the current request is stateful.
     *
     * @var null|Closure(Request): bool
     */
    protected static ?Closure $statefulRequestResolver = null;

    /**
     * The closure used to resolve stateful domains for the current request.
     *
     * @var null|Closure(Request): array<int, string>
     */
    protected static ?Closure $statefulDomainsResolver = null;

    /**
     * The internal fallback closure used when no application resolver is registered.
     *
     * @var null|Closure(Request): bool
     */
    protected static ?Closure $defaultStatefulRequestResolver = null;

    /**
     * Handle the incoming requests.
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = (new Pipeline(app()))->send($request)->through(
            static::fromFrontend($request) ? $this->frontendMiddleware() : []
        )->then(function ($request) use ($next) {
            return $next($request);
        });

        return $response;
    }

    /**
     * Get the middleware that should be applied to requests from the "frontend".
     *
     * @return array<int, mixed>
     */
    protected function frontendMiddleware(): array
    {
        $configuredMiddleware = array_replace([
            'authenticate_session' => null,
            'encrypt_cookies' => EncryptCookies::class,
            'validate_csrf_token' => PreventRequestForgery::class,
        ], config()->array('sanctum.middleware', []));

        $middleware = [
            $configuredMiddleware['encrypt_cookies'],
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            $configuredMiddleware['validate_csrf_token'],
            $configuredMiddleware['authenticate_session'],
        ];

        $filtered = [];

        foreach ($middleware as $candidate) {
            if ($candidate !== null
                && $candidate !== ''
                && ! in_array($candidate, $filtered, true)) {
                $filtered[] = $candidate;
            }
        }

        array_unshift($filtered, function (Request $request, Closure $next) {
            $request->attributes->set('sanctum', true);

            return $next($request);
        });

        return $filtered;
    }

    /**
     * Determine if the given request is from the first-party application frontend.
     */
    public static function fromFrontend(Request $request): bool
    {
        if (static::$statefulRequestResolver !== null) {
            return (static::$statefulRequestResolver)($request);
        }

        if (static::$statefulDomainsResolver === null && static::$defaultStatefulRequestResolver !== null) {
            return (static::$defaultStatefulRequestResolver)($request);
        }

        $domain = $request->headers->get('referer') ?: $request->headers->get('origin');

        if (is_null($domain)) {
            return false;
        }

        $domain = Str::replaceFirst('https://', '', $domain);
        $domain = Str::replaceFirst('http://', '', $domain);
        $domain = Str::endsWith($domain, '/') ? $domain : "{$domain}/";

        $stateful = self::resolveStatefulDomains($request);

        return Str::is(Collection::make($stateful)->map(function ($uri) use ($request) {
            $uri = $uri === Sanctum::$currentRequestHostPlaceholder ? $request->getHttpHost() : $uri;

            return trim($uri) . '/*';
        })->all(), $domain);
    }

    /**
     * Get the domains that should be treated as stateful.
     *
     * @return array<int, string>
     */
    private static function resolveStatefulDomains(Request $request): array
    {
        if (static::$statefulDomainsResolver !== null) {
            return self::filterDomainList((static::$statefulDomainsResolver)($request));
        }

        return self::filterDomainList(config()->array('sanctum.stateful_domains'));
    }

    /**
     * Filter a stateful domain list to non-empty strings.
     *
     * @return array<int, string>
     */
    private static function filterDomainList(mixed $domains): array
    {
        return is_array($domains)
            ? array_values(array_filter(
                $domains,
                static fn (mixed $domain): bool => is_string($domain) && $domain !== ''
            ))
            : [];
    }

    /**
     * Register a closure that determines whether the current request is stateful.
     *
     * The closure receives the current request and returns the final stateful
     * decision. Persists for the worker lifetime.
     *
     * @param null|Closure(Request): bool $callback
     */
    #[BootOnly]
    public static function resolveStatefulRequestsUsing(?Closure $callback): void
    {
        static::$statefulRequestResolver = $callback;
    }

    /**
     * Register a closure that resolves stateful domains for the current request.
     *
     * The closure receives the current request and returns the stateful
     * domain list; useful when the list varies by host or other request
     * data. Persists for the worker lifetime.
     *
     * @param null|Closure(Request): array<int, string> $callback
     */
    #[BootOnly]
    public static function resolveStatefulDomainsUsing(?Closure $callback): void
    {
        static::$statefulDomainsResolver = $callback;
    }

    /**
     * Register an internal fallback closure that determines whether a request is stateful.
     *
     * Used only when neither resolveStatefulRequestsUsing() nor resolveStatefulDomainsUsing()
     * is registered. Persists for the worker lifetime.
     *
     * @internal
     *
     * @param null|Closure(Request): bool $callback
     */
    #[BootOnly]
    public static function resolveDefaultStatefulRequestsUsing(?Closure $callback): void
    {
        static::$defaultStatefulRequestResolver = $callback;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$statefulRequestResolver = null;
        static::$statefulDomainsResolver = null;
        static::$defaultStatefulRequestResolver = null;
    }
}
