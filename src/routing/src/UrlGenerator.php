<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use BackedEnum;
use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Routing\UrlGenerator as UrlGeneratorContract;
use Hypervel\Contracts\Routing\UrlRoutable;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Http\Request;
use Hypervel\Routing\Exceptions\UrlGenerationException;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

use function array_key_exists;
use function array_map;
use function array_merge;
use function call_user_func;
use function ctype_digit;
use function explode;
use function filter_var;
use function hash_equals;
use function hash_hmac;
use function implode;
use function in_array;
use function is_array;
use function is_null;
use function is_string;
use function ksort;
use function ltrim;
use function parse_str;
use function parse_url;
use function preg_last_error_msg;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function rtrim;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function trim;

class UrlGenerator implements UrlGeneratorContract
{
    use InteractsWithTime;
    use Macroable;

    /**
     * The current request's URL scheme.
     */
    protected const string SCHEME_CONTEXT_KEY = '__routing.url.scheme';

    /**
     * The current request's root URL.
     */
    protected const string ROOT_CONTEXT_KEY = '__routing.url.root';

    /**
     * Context key for the forced root URL override.
     */
    protected const string FORCED_ROOT_CONTEXT_KEY = '__routing.url.forced_root';

    /**
     * Context key for the forced asset root URL override.
     */
    protected const string FORCED_ASSET_ROOT_CONTEXT_KEY = '__routing.url.forced_asset_root';

    /**
     * Context key for request-scoped default route parameters.
     */
    protected const string DEFAULT_PARAMETERS_CONTEXT_KEY = '__routing.url.default_parameters';

    /**
     * The route collection.
     */
    protected RouteCollectionInterface $routes;

    /**
     * The request instance.
     */
    protected Request $request;

    /**
     * The asset root URL.
     */
    protected ?string $assetRoot = null;

    /**
     * The forced scheme for URLs.
     */
    protected ?string $forceScheme = null;

    /**
     * The root namespace being applied to controller actions.
     */
    protected ?string $rootNamespace = null;

    /**
     * The session resolver callable.
     *
     * @var null|callable
     */
    protected $sessionResolver;

    /**
     * The encryption key resolver callable.
     *
     * @var null|callable
     */
    protected $keyResolver;

    /**
     * The missing named route resolver callable.
     *
     * @var null|callable
     */
    protected $missingNamedRouteResolver;

    /**
     * The callback used to resolve the URL origin.
     */
    protected ?Closure $originResolver = null;

    /**
     * The callback used to resolve default route parameters.
     */
    protected ?Closure $defaultsResolver = null;

    /**
     * The callback to use to format hosts.
     */
    protected ?Closure $formatHostUsing = null;

    /**
     * The callback to use to format paths.
     */
    protected ?Closure $formatPathUsing = null;

    /**
     * The route URL generator instance.
     */
    protected ?RouteUrlGenerator $routeGenerator = null;

    /**
     * Create a new URL generator instance.
     */
    public function __construct(RouteCollectionInterface $routes, Request $request, ?string $assetRoot = null)
    {
        $this->routes = $routes;
        $this->assetRoot = $assetRoot;

        $this->setRequest($request);
    }

    /**
     * Get the full URL for the current request.
     */
    public function full(): string
    {
        return $this->getRequest()->fullUrl();
    }

    /**
     * Get the current URL for the request.
     */
    public function current(): string
    {
        return $this->to('/' . ltrim($this->getRequest()->getPathInfo(), '/'));
    }

    /**
     * Get the URL for the previous request.
     */
    public function previous(false|string $fallback = false): string
    {
        return $this->inferredPreviousUrl(enforceSameOrigin: false) ?: $this->to($fallback ?: '/');
    }

    /**
     * Get the previous URL without supplying a default destination.
     *
     * @internal
     */
    public function inferredPreviousUrl(bool $enforceSameOrigin): ?string
    {
        $request = $this->getRequest();
        $referrer = $request->headers->get('referer');

        if ($referrer) {
            $url = $this->to($referrer);
            if (! $enforceSameOrigin) {
                return $url;
            }

            $sameOriginUrl = $request->sameOriginUrl($url);
            if ($sameOriginUrl !== null) {
                return $sameOriginUrl;
            }
        }

        $previous = $this->getPreviousUrlFromSession();
        if ($previous === null || $previous === '') {
            return null;
        }

        $url = $this->to($previous);

        return $enforceSameOrigin ? $request->sameOriginUrl($url) : $url;
    }

    /**
     * Get the previous path info for the request.
     */
    public function previousPath(false|string $fallback = false): string
    {
        $previousPath = parse_url($this->previous($fallback), PHP_URL_PATH);

        if (! is_string($previousPath) || $previousPath === '') {
            return '/';
        }

        $basePath = parse_url($this->to('/'), PHP_URL_PATH) ?: '';
        $previousPath = $basePath !== '/'
            ? preg_replace('#^' . preg_quote($basePath, '#') . '(?=/|$)#', '', $previousPath) ?? throw new RuntimeException(preg_last_error_msg())
            : $previousPath;

        return rtrim($previousPath, '/') ?: '/';
    }

    /**
     * Get the previous URL from the session if possible.
     */
    protected function getPreviousUrlFromSession(): ?string
    {
        return $this->getSession()?->previousUrl();
    }

    /**
     * Generate an absolute URL to the given path.
     */
    public function to(string $path, mixed $extra = [], ?bool $secure = null): string
    {
        // First we will check if the URL is already a valid URL. If it is we will not
        // try to generate a new one but will simply return the URL as is, which is
        // convenient since developers do not always have to check if it's valid.
        if ($this->isValidUrl($path)) {
            return $path;
        }

        $tail = implode(
            '/',
            array_map(
                'rawurlencode',
                $this->formatParameters($extra)
            )
        );

        // Once we have the scheme we will compile the "tail" by collapsing the values
        // into a single string delimited by slashes. This just makes it convenient
        // for passing the array of parameters to this URL as a list of segments.
        $root = $this->formatRoot($this->formatScheme($secure));

        [$path, $query] = $this->extractQueryString($path);

        return $this->format(
            $root,
            '/' . trim($path . '/' . $tail, '/')
        ) . $query;
    }

    /**
     * Generate an absolute URL with the given query parameters.
     */
    public function query(string $path, array $query = [], mixed $extra = [], ?bool $secure = null): string
    {
        [$path, $existingQueryString] = $this->extractQueryString($path);

        parse_str(Str::after($existingQueryString, '?'), $existingQueryArray);

        return rtrim($this->to($path . '?' . Arr::query(
            array_merge($existingQueryArray, $query)
        ), $extra, $secure), '?');
    }

    /**
     * Generate a secure, absolute URL to the given path.
     */
    public function secure(string $path, mixed $parameters = []): string
    {
        return $this->to($path, $parameters, true);
    }

    /**
     * Generate the URL to an application asset.
     */
    public function asset(string $path, ?bool $secure = null): string
    {
        if ($this->isValidUrl($path)) {
            return $path;
        }

        // Once we get the root URL, we will check to see if it contains an index.php
        // file in the paths. If it does, we will remove it since it is not needed
        // for asset paths, but only for routes to endpoints in the application.
        $forcedAssetRoot = CoroutineContext::get(self::FORCED_ASSET_ROOT_CONTEXT_KEY);

        $root = ($forcedAssetRoot ?? $this->assetRoot)
            ?: $this->formatRoot(
                $this->formatScheme($secure),
                $this->resolveRoot(useOriginResolver: false),
            );

        return Str::finish($this->removeIndex($root), '/') . trim($path, '/');
    }

    /**
     * Generate the URL to a secure asset.
     */
    public function secureAsset(string $path): string
    {
        return $this->asset($path, true);
    }

    /**
     * Generate the URL to an asset from a custom root domain such as CDN, etc.
     */
    public function assetFrom(string $root, string $path, ?bool $secure = null): string
    {
        // Once we get the root URL, we will check to see if it contains an index.php
        // file in the paths. If it does, we will remove it since it is not needed
        // for asset paths, but only for routes to endpoints in the application.
        $root = $this->formatRoot($this->formatScheme($secure), $root);

        return $this->removeIndex($root) . '/' . trim($path, '/');
    }

    /**
     * Remove the index.php file from a path.
     */
    protected function removeIndex(string $root): string
    {
        $i = 'index.php';

        return str_contains($root, $i) ? str_replace('/' . $i, '', $root) : $root;
    }

    /**
     * Get the default scheme for a raw URL.
     */
    public function formatScheme(?bool $secure = null): string
    {
        if (! is_null($secure)) {
            return $secure ? 'https://' : 'http://';
        }

        if ($this->forceScheme !== null) {
            return $this->forceScheme;
        }

        // Only the current request can share cached scheme and root values. Cloned generators can have different fallback requests.
        if (static::class !== self::class && ($request = $this->getRequest()) !== RequestContext::getOrNull()) {
            return $request->getScheme() . '://';
        }

        return RequestContext::getValue(self::SCHEME_CONTEXT_KEY)
            ?? (($request = RequestContext::getOrNull()) === null
                ? $this->request->getScheme() . '://'
                : RequestContext::setValue(self::SCHEME_CONTEXT_KEY, $request->getScheme() . '://'));
    }

    /**
     * Create a signed route URL for a named route.
     *
     * @throws InvalidArgumentException
     */
    public function signedRoute(BackedEnum|string $name, mixed $parameters = [], DateInterval|DateTimeInterface|int|null $expiration = null, bool $absolute = true): string
    {
        $this->ensureSignedRouteParametersAreNotReserved(
            $parameters = Arr::wrap($parameters)
        );

        if ($expiration) {
            $parameters = $parameters + ['expires' => $this->availableAt($expiration)];
        }

        ksort($parameters);

        // @phpstan-ignore argument.type (the routing service provider sets the key resolver)
        $key = call_user_func($this->keyResolver);
        $signature = hash_hmac(
            'sha256',
            $this->route($name, $parameters, $absolute),
            is_array($key) ? $key[0] : $key
        );
        $url = $this->route($name, $parameters + ['signature' => $signature], $absolute);

        // Positional values can replace reserved query values, while placeholders can consume the signature or expiry.
        // @phpstan-ignore argument.type (a generated URL can be parsed)
        $query = HeaderUtils::parseQuery(parse_url($url, PHP_URL_QUERY) ?? '');

        if (($query['signature'] ?? null) !== $signature) {
            throw new InvalidArgumentException(
                '"Signature" is a reserved parameter when generating signed routes. Please rename your route parameter.'
            );
        }

        if (($query['expires'] ?? null) !== (isset($parameters['expires']) ? (string) $parameters['expires'] : null)) {
            throw new InvalidArgumentException(
                '"Expires" is a reserved parameter when generating signed routes. Please rename your route parameter.'
            );
        }

        return $url;
    }

    /**
     * Ensure the given signed route parameters are not reserved.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws InvalidArgumentException
     */
    protected function ensureSignedRouteParametersAreNotReserved(array $parameters): void
    {
        if (array_key_exists('signature', $parameters)) {
            throw new InvalidArgumentException(
                '"Signature" is a reserved parameter when generating signed routes. Please rename your route parameter.'
            );
        }

        if (array_key_exists('expires', $parameters)) {
            throw new InvalidArgumentException(
                '"Expires" is a reserved parameter when generating signed routes. Please rename your route parameter.'
            );
        }
    }

    /**
     * Create a temporary signed route URL for a named route.
     */
    public function temporarySignedRoute(BackedEnum|string $name, DateInterval|DateTimeInterface|int $expiration, mixed $parameters = [], bool $absolute = true): string
    {
        return $this->signedRoute($name, $parameters, $expiration, $absolute);
    }

    /**
     * Determine if the given request has a valid signature.
     *
     * @param array<int, string>|Closure $ignoreQuery
     */
    public function hasValidSignature(Request $request, bool $absolute = true, Closure|array $ignoreQuery = []): bool
    {
        return $this->hasCorrectSignature($request, $absolute, $ignoreQuery)
            && $this->signatureHasNotExpired($request);
    }

    /**
     * Determine if the given request has a valid signature for a relative URL.
     *
     * @param array<int, string>|Closure $ignoreQuery
     */
    public function hasValidRelativeSignature(Request $request, Closure|array $ignoreQuery = []): bool
    {
        return $this->hasValidSignature($request, false, $ignoreQuery);
    }

    /**
     * Determine if the signature from the given request matches the URL.
     *
     * @param array<int, string>|Closure $ignoreQuery
     */
    public function hasCorrectSignature(Request $request, bool $absolute = true, Closure|array $ignoreQuery = []): bool
    {
        $signature = $request->query('signature');

        if (! is_string($signature)) {
            return false;
        }

        $url = $absolute
            ? rtrim($request->getSchemeAndHttpHost() . $request->getBaseUrl() . $request->getPathInfo(), '/')
            : '/' . trim($request->getPathInfo(), '/');

        // Keep this explode() to avoid an extra Stringable allocation per call.
        $queryString = (new Collection(explode('&', (string) $request->server->get('QUERY_STRING'))))
            ->reject(function ($parameter) use ($ignoreQuery) {
                $parameter = Str::before($parameter, '=');

                if ($parameter === 'signature') {
                    return true;
                }

                if ($ignoreQuery instanceof Closure) {
                    return $ignoreQuery($parameter);
                }

                return in_array($parameter, $ignoreQuery, true);
            })
            ->join('&');

        $original = rtrim($url . '?' . $queryString, '?');

        // @phpstan-ignore argument.type (the routing service provider sets the key resolver)
        $keys = call_user_func($this->keyResolver);

        $keys = is_array($keys) ? $keys : [$keys];

        // Keep this loop to avoid an extra callback per item.
        foreach ($keys as $key) {
            if (hash_equals(
                hash_hmac('sha256', $original, $key),
                $signature
            )) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the expires timestamp from the given request is not from the past.
     */
    public function signatureHasNotExpired(Request $request): bool
    {
        $expires = $request->query('expires');

        if ($expires === null) {
            // Read the raw query verified by hasCorrectSignature(), avoiding a parse/sort/rebuild before parsing again.
            // Parsing the parameters together would stop at "max_input_vars" and miss an expiration after it.
            foreach (explode('&', (string) $request->server->get('QUERY_STRING')) as $parameter) {
                $query = HeaderUtils::parseQuery($parameter);

                if (array_key_exists('expires', $query)) {
                    $expires = $query['expires'];
                }
            }
        }

        if ($expires !== null && (! is_string($expires) || ! ctype_digit($expires))) {
            return false;
        }

        return $expires === null || CarbonImmutable::now()->getTimestamp() <= $expires;
    }

    /**
     * Get the URL to a named route.
     *
     * @throws RouteNotFoundException
     * @throws InvalidArgumentException
     * @throws UrlGenerationException
     */
    public function route(BackedEnum|string $name, mixed $parameters = [], bool $absolute = true): string
    {
        if ($name instanceof BackedEnum) {
            $name = $name->value;

            if (! is_string($name)) {
                throw new InvalidArgumentException('Attribute [name] expects a string backed enum.');
            }
        }

        if (! is_null($route = $this->routes->getByName($name))) {
            return $this->toRoute($route, $parameters, $absolute);
        }

        if (! is_null($this->missingNamedRouteResolver)
            && ! is_null($url = call_user_func($this->missingNamedRouteResolver, $name, $parameters, $absolute))) {
            return $url;
        }

        throw new RouteNotFoundException("Route [{$name}] not defined.");
    }

    /**
     * Get the URL for a given route instance.
     *
     * @throws UrlGenerationException
     */
    public function toRoute(Route $route, mixed $parameters, bool $absolute): string
    {
        return $this->routeUrl()->to(
            $route,
            $parameters,
            $absolute
        );
    }

    /**
     * Get the URL to a controller action.
     *
     * @throws InvalidArgumentException
     */
    public function action(array|string $action, mixed $parameters = [], bool $absolute = true): string
    {
        if (is_null($route = $this->routes->getByAction($action = $this->formatAction($action)))) {
            throw new InvalidArgumentException("Action {$action} not defined.");
        }

        return $this->toRoute($route, $parameters, $absolute);
    }

    /**
     * Format the given controller action.
     *
     * @param array<int, string>|string $action
     */
    protected function formatAction(array|string $action): string
    {
        if (is_array($action)) {
            $action = '\\' . implode('@', $action);
        }

        if ($this->rootNamespace && ! str_starts_with($action, '\\')) {
            return $this->rootNamespace . '\\' . $action;
        }

        return trim($action, '\\');
    }

    /**
     * Format the array of URL parameters.
     *
     * @return array<array-key, mixed>
     */
    public function formatParameters(mixed $parameters): array
    {
        $formatted = [];

        foreach (Arr::wrap($parameters) as $key => $parameter) {
            $formatted[$key] = match (true) {
                $parameter instanceof UrlRoutable => $parameter->getRouteKey(),
                $parameter === true => '1',
                $parameter === false => '0',
                default => $parameter,
            };
        }

        return $formatted;
    }

    /**
     * Extract the query string from the given path.
     *
     * @return array{string, string}
     */
    protected function extractQueryString(string $path): array
    {
        if (($queryPosition = strpos($path, '?')) !== false) {
            return [
                substr($path, 0, $queryPosition),
                substr($path, $queryPosition),
            ];
        }

        return [$path, ''];
    }

    /**
     * Get the base URL for the request.
     */
    public function formatRoot(string $scheme, ?string $root = null): string
    {
        $root ??= $this->resolveRoot();

        $start = str_starts_with($root, 'http://') ? 'http://' : 'https://';

        if ($scheme === $start) {
            return $root;
        }

        return str_starts_with($root, $start)
            ? $scheme . substr($root, strlen($start))
            : Str::replaceFirst($start, $scheme, $root);
    }

    /**
     * Resolve the root URL for the current coroutine.
     */
    protected function resolveRoot(bool $useOriginResolver = true): string
    {
        $root = CoroutineContext::get(self::FORCED_ROOT_CONTEXT_KEY) ?: null;

        if ($root === null && $useOriginResolver && $this->originResolver !== null) {
            $resolvedRoot = ($this->originResolver)();
            $root = $resolvedRoot === null ? null : rtrim($resolvedRoot, '/');
        }

        if ($root) {
            return $root;
        }

        if (static::class !== self::class && ($request = $this->getRequest()) !== RequestContext::getOrNull()) {
            return $request->root();
        }

        return RequestContext::getValue(self::ROOT_CONTEXT_KEY)
            ?? (($request = RequestContext::getOrNull()) === null
                ? $this->request->root()
                : RequestContext::setValue(self::ROOT_CONTEXT_KEY, $request->root()));
    }

    /**
     * Format the given URL segments into a single URL.
     */
    public function format(string $root, string $path, ?Route $route = null): string
    {
        $path = '/' . trim($path, '/');

        if ($this->formatHostUsing) {
            $root = call_user_func($this->formatHostUsing, $root, $route);
        }

        if ($this->formatPathUsing) {
            $path = call_user_func($this->formatPathUsing, $path, $route);
        }

        return trim($root . $path, '/');
    }

    /**
     * Determine if the given path is a valid URL.
     */
    public function isValidUrl(string $path): bool
    {
        if (preg_match('~^(#|//|https?://|(mailto|tel|sms):)~', $path)) {
            return true;
        }

        return str_contains($path, ':') && filter_var($path, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Get the route URL generator instance.
     *
     * The RouteUrlGenerator is cached on the instance for its default parameters,
     * but its request is always resolved fresh from the UrlGenerator to ensure
     * coroutine safety in Swoole's long-lived workers.
     */
    protected function routeUrl(): RouteUrlGenerator
    {
        if (! $this->routeGenerator) {
            $this->routeGenerator = new RouteUrlGenerator($this);
        }

        return $this->routeGenerator;
    }

    /**
     * Register the default route parameter resolver.
     *
     * The callback persists on the worker-shared URL generator and is
     * evaluated for subsequent route generations across all coroutines.
     */
    #[BootOnly(whenShared: true)]
    public function resolveDefaultsUsing(?Closure $resolver): void
    {
        $this->defaultsResolver = $resolver;
    }

    /**
     * Set the default named parameters used by the URL generator.
     *
     * Inside a coroutine, the defaults apply to that coroutine only: the
     * current request, job, scheduled task or command. Outside one, as when
     * a service provider boots, they are stored on the worker-shared route URL
     * generator and apply to everything the worker handles afterwards.
     */
    public function defaults(array $defaults): void
    {
        if (Coroutine::inCoroutine()) {
            CoroutineContext::set(
                self::DEFAULT_PARAMETERS_CONTEXT_KEY,
                array_merge(CoroutineContext::get(self::DEFAULT_PARAMETERS_CONTEXT_KEY, []), $defaults)
            );

            return;
        }

        $this->routeUrl()->defaults($defaults);
    }

    /**
     * Get the effective default named parameters used by the URL generator.
     */
    public function getDefaultParameters(): array
    {
        $defaults = $this->routeUrl()->defaultParameters;

        if ($this->defaultsResolver !== null
            && ($resolvedDefaults = ($this->defaultsResolver)()) !== null) {
            $defaults = array_merge($defaults, $resolvedDefaults);
        }

        return array_merge(
            $defaults,
            CoroutineContext::get(self::DEFAULT_PARAMETERS_CONTEXT_KEY, []),
        );
    }

    /**
     * Replace the default route parameters for the current coroutine.
     */
    public function useDefaults(?array $defaults): void
    {
        if ($defaults === null) {
            CoroutineContext::forget(self::DEFAULT_PARAMETERS_CONTEXT_KEY);

            return;
        }

        CoroutineContext::set(self::DEFAULT_PARAMETERS_CONTEXT_KEY, $defaults);
    }

    /**
     * Get the default route parameter overrides for the current coroutine.
     */
    public function getDefaultParameterOverrides(): array
    {
        return CoroutineContext::get(self::DEFAULT_PARAMETERS_CONTEXT_KEY, []);
    }

    /**
     * Force the scheme for URLs.
     *
     * The scheme is stored on the worker-shared URL generator singleton and
     * affects subsequent requests across coroutines; not safe to call
     * per-request.
     */
    #[BootOnly(whenShared: true)]
    public function forceScheme(?string $scheme): void
    {
        $this->forceScheme = $scheme ? $scheme . '://' : null;
    }

    /**
     * Get the forced scheme for URLs.
     */
    public function getForcedScheme(): ?string
    {
        return $this->forceScheme;
    }

    /**
     * Force the use of the HTTPS scheme for all generated URLs.
     *
     * The scheme is stored on the worker-shared URL generator singleton and
     * affects subsequent requests across coroutines; not safe to call
     * per-request.
     */
    #[BootOnly(whenShared: true)]
    public function forceHttps(bool $force = true): void
    {
        $this->forceScheme($force ? 'https' : null);
    }

    /**
     * Register the URL origin resolver.
     *
     * The callback persists on the worker-shared URL generator and is
     * evaluated for subsequent URL generations across all coroutines.
     */
    #[BootOnly(whenShared: true)]
    public function resolveOriginUsing(?Closure $resolver): void
    {
        $this->originResolver = $resolver;
    }

    /**
     * Set the URL origin for the current coroutine.
     *
     * Stored in coroutine Context so one request, job, or command cannot
     * affect concurrent work.
     */
    public function useOrigin(?string $root): void
    {
        if ($root !== null) {
            CoroutineContext::set(self::FORCED_ROOT_CONTEXT_KEY, rtrim($root, '/'));
        } else {
            CoroutineContext::forget(self::FORCED_ROOT_CONTEXT_KEY);
        }
    }

    /**
     * Get the URL origin override for the current coroutine.
     */
    public function getForcedOrigin(): ?string
    {
        return CoroutineContext::get(self::FORCED_ROOT_CONTEXT_KEY);
    }

    /**
     * Set the asset URL origin for the current coroutine.
     *
     * Stored in coroutine Context so one request, job, or command cannot
     * affect concurrent work.
     */
    public function useAssetOrigin(?string $root): void
    {
        if ($root !== null) {
            CoroutineContext::set(self::FORCED_ASSET_ROOT_CONTEXT_KEY, rtrim($root, '/'));
        } else {
            CoroutineContext::forget(self::FORCED_ASSET_ROOT_CONTEXT_KEY);
        }
    }

    /**
     * Get the asset URL origin override for the current coroutine.
     */
    public function getForcedAssetOrigin(): ?string
    {
        return CoroutineContext::get(self::FORCED_ASSET_ROOT_CONTEXT_KEY);
    }

    /**
     * Set a callback to be used to format the host of generated URLs.
     *
     * The callback persists on the singleton URL generator and affects
     * every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function formatHostUsing(Closure $callback): static
    {
        $this->formatHostUsing = $callback;

        return $this;
    }

    /**
     * Set a callback to be used to format the path of generated URLs.
     *
     * The callback persists on the singleton URL generator and affects
     * every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function formatPathUsing(Closure $callback): static
    {
        $this->formatPathUsing = $callback;

        return $this;
    }

    /**
     * Get the path formatter being used by the URL generator.
     */
    public function pathFormatter(): Closure
    {
        return $this->formatPathUsing ?: function ($path) {
            return $path;
        };
    }

    /**
     * Get the request instance.
     *
     * In Swoole's long-lived workers, the UrlGenerator is a singleton.
     * The request must be resolved from the coroutine-local RequestContext
     * to avoid one coroutine's request leaking to another.
     */
    public function getRequest(): Request
    {
        return RequestContext::getOrNull() ?? $this->request;
    }

    /**
     * Set the current request instance.
     *
     * Per-request code should rely on RequestContext (read first by
     * getRequest()); this setter writes the singleton UrlGenerator's fallback
     * request used outside coroutine contexts, plus mutates the shared
     * routeGenerator — runtime use races across coroutines.
     */
    #[TestsOnly(whenShared: true)]
    public function setRequest(Request $request): void
    {
        $this->request = $request;

        RequestContext::forgetValue(self::ROOT_CONTEXT_KEY);
        RequestContext::forgetValue(self::SCHEME_CONTEXT_KEY);

        tap($this->routeGenerator?->defaultParameters ?: [], function ($defaults) {
            $this->routeGenerator = null;

            if (! empty($defaults)) {
                $this->routeUrl()->defaults($defaults);
            }
        });
    }

    /**
     * Set the route collection.
     *
     * Replacing the collection mutates the singleton URL generator for every
     * subsequent request.
     *
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function setRoutes(RouteCollectionInterface $routes): static
    {
        $this->routes = $routes;

        return $this;
    }

    /**
     * Get the session implementation from the resolver.
     */
    protected function getSession(): mixed
    {
        if ($this->sessionResolver) {
            return call_user_func($this->sessionResolver);
        }

        return null;
    }

    /**
     * Set the session resolver for the generator.
     *
     * The resolver persists on the singleton URL generator and affects
     * every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setSessionResolver(callable $sessionResolver): static
    {
        $this->sessionResolver = $sessionResolver;

        return $this;
    }

    /**
     * Set the encryption key resolver.
     *
     * The resolver persists on the singleton URL generator and affects
     * every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setKeyResolver(callable $keyResolver): static
    {
        $this->keyResolver = $keyResolver;

        return $this;
    }

    /**
     * Clone a new instance of the URL generator with a different encryption key resolver.
     */
    public function withKeyResolver(callable $keyResolver): static
    {
        return (clone $this)->setKeyResolver($keyResolver);
    }

    /**
     * Set the callback that should be used to attempt to resolve missing named routes.
     *
     * The callback persists on the singleton URL generator and affects
     * every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function resolveMissingNamedRoutesUsing(callable $missingNamedRouteResolver): static
    {
        $this->missingNamedRouteResolver = $missingNamedRouteResolver;

        return $this;
    }

    /**
     * Get the root controller namespace.
     */
    public function getRootControllerNamespace(): ?string
    {
        return $this->rootNamespace;
    }

    /**
     * Set the root controller namespace.
     *
     * The namespace persists on the singleton URL generator and affects
     * every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setRootControllerNamespace(string $rootNamespace): static
    {
        $this->rootNamespace = $rootNamespace;

        return $this;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
