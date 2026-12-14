<?php

declare(strict_types=1);

namespace Hypervel\Http\Middleware;

use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Request;
use Hypervel\Support\Attributes\BootOnly;
use Symfony\Component\HttpFoundation\Response;

use function array_filter;
use function array_values;
use function is_array;
use function is_callable;
use function is_null;
use function is_string;
use function parse_url;
use function preg_quote;

class TrustHosts
{
    // Never matches; keeps trusted-host validation enabled when no hosts are trusted.
    private const string REJECT_ALL_HOST_PATTERN = '(?!)';

    /**
     * The application instance.
     */
    protected Application $app;

    /**
     * The trusted hosts that have been configured to always be trusted.
     *
     * @var null|array<int, string>|(Closure(): array<int, string>)
     */
    protected static array|Closure|null $alwaysTrust = null;

    /**
     * The closure used to resolve trusted hosts for the current request.
     *
     * @var null|Closure(Request): array<int, string>
     */
    protected static ?Closure $hostsResolver = null;

    /**
     * Indicates whether subdomains of the application URL should be trusted.
     */
    protected static ?bool $subdomains = null;

    /**
     * Create a new middleware instance.
     */
    public function __construct(Application $app)
    {
        $this->app = $app;
    }

    /**
     * Get the host patterns that should be trusted.
     *
     * @return array<int, null|string>
     */
    public function hosts(): array
    {
        if (is_null(static::$alwaysTrust)) {
            return [static::$subdomains === false
                ? $this->applicationUrlWithoutSubdomains()
                : $this->allSubdomainsOfApplicationUrl()];
        }

        $hosts = match (true) {
            is_array(static::$alwaysTrust) => static::$alwaysTrust,
            static::$alwaysTrust instanceof Closure => (static::$alwaysTrust)(),
        };

        if (static::$subdomains) {
            $hosts[] = $this->allSubdomainsOfApplicationUrl();
        }

        return $hosts;
    }

    /**
     * Handle the incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->shouldSpecifyTrustedHosts()) {
            Request::setTrustedHosts($this->resolveTrustedHostPatterns($request));
        }

        return $next($request);
    }

    /**
     * Get the trusted host patterns for the current request.
     *
     * @return array<int, string>
     */
    protected function resolveTrustedHostPatterns(Request $request): array
    {
        $resolved = static::$hostsResolver instanceof Closure
            ? (static::$hostsResolver)($request)
            : $this->hosts();

        $hosts = is_array($resolved)
            ? array_values(array_filter($resolved, static fn (mixed $host): bool => is_string($host) && $host !== ''))
            : [];

        return $hosts === []
            ? [self::REJECT_ALL_HOST_PATTERN]
            : $hosts;
    }

    /**
     * Specify the hosts that should always be trusted.
     *
     * The list persists in static properties for the worker lifetime and
     * applies to every subsequent request.
     *
     * @param null|array<int, string>|(callable(): array<int, string>) $hosts
     */
    #[BootOnly]
    public static function at(array|callable|null $hosts, bool $subdomains = true): void
    {
        static::$alwaysTrust = is_callable($hosts) ? $hosts(...) : $hosts;
        static::$subdomains = $subdomains;
    }

    /**
     * Register a closure that resolves trusted hosts for the current request.
     *
     * The callback persists in static state for the worker lifetime and fully
     * replaces the static trusted host list for every subsequent request.
     *
     * @param null|Closure(Request): array<int, string> $callback
     */
    #[BootOnly]
    public static function resolveHostsUsing(?Closure $callback): void
    {
        static::$hostsResolver = $callback;
    }

    /**
     * Determine if the application should specify trusted hosts.
     */
    protected function shouldSpecifyTrustedHosts(): bool
    {
        return ! $this->app->environment('local')
               && ! $this->app->runningUnitTests();
    }

    /**
     * Get a regular expression matching the application URL and all of its subdomains.
     */
    protected function allSubdomainsOfApplicationUrl(): ?string
    {
        return $this->applicationHostPattern(includeSubdomains: true);
    }

    /**
     * Get a regular expression matching only the application URL, excluding its subdomains.
     */
    protected function applicationUrlWithoutSubdomains(): ?string
    {
        return $this->applicationHostPattern(includeSubdomains: false);
    }

    /**
     * Build a trusted host pattern from the configured application URL.
     */
    private function applicationHostPattern(bool $includeSubdomains): ?string
    {
        $url = $this->app->make('config')->nullableString('app.url');

        if ($url === null) {
            return null;
        }

        if ($host = parse_url($url, PHP_URL_HOST)) {
            return ($includeSubdomains ? '^(.+\.)?' : '^') . preg_quote($host) . '$';
        }

        return null;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$alwaysTrust = null;
        static::$hostsResolver = null;
        static::$subdomains = null;
    }
}
