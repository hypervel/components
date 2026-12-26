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
use Hypervel\Support\Str;
use Symfony\Component\HttpFoundation\Response;

use function array_replace;
use function array_unshift;
use function in_array;
use function is_array;
use function is_null;
use function is_string;
use function mb_check_encoding;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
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
        )->then($next);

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
        $domain = str_ends_with($domain, '/') ? $domain : "{$domain}/";

        $domains = static::$statefulDomainsResolver !== null
            ? (static::$statefulDomainsResolver)($request)
            : config()->array('sanctum.stateful_domains');

        if (! is_array($domains)) {
            return false;
        }

        // The host must still be validated when an earlier domain matches.
        $httpHost = in_array(Sanctum::$currentRequestHostPlaceholder, $domains, true)
            ? $request->getHttpHost()
            : null;

        foreach ($domains as $candidate) {
            if (! is_string($candidate) || $candidate === '') {
                continue;
            }

            // @phpstan-ignore argument.type (the host is read whenever the placeholder is among the domains)
            $prefix = trim($candidate === Sanctum::$currentRequestHostPlaceholder ? $httpHost : $candidate) . '/';

            if (str_contains($prefix, '*')) {
                if (Str::is($prefix . '*', $domain)) {
                    return true;
                }
            } elseif (str_starts_with($domain, $prefix)) {
                // Str::is uses a UTF-8 pattern for the trailing wildcard.
                return mb_check_encoding($domain, 'UTF-8');
            }
        }

        return false;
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
