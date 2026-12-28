<?php

declare(strict_types=1);

namespace Hypervel\Http;

use ArrayAccess;
use Closure;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Session\Session;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Routing\Route;
use Hypervel\Session\SymfonySessionDecorator;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\IpAddress;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\Uri;
use InvalidArgumentException;
use Override;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\HttpFoundation\Exception\ConflictingHeadersException;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\FileBag;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\ServerBag;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

use function array_filter;
use function array_map;
use function array_merge;
use function array_reverse;
use function array_values;
use function call_user_func;
use function count;
use function explode;
use function filter_var;
use function hash;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_null;
use function is_string;
use function json_decode;
use function microtime;
use function preg_last_error_msg;
use function preg_match;
use function preg_replace;
use function rawurldecode;
use function round;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcasecmp;
use function strpos;
use function strrchr;
use function strrpos;
use function strtolower;
use function substr;
use function trim;

/**
 * @method array<array-key, mixed> validate(array<array-key, mixed> $rules, mixed ...$params)
 * @method array<array-key, mixed> validateWithBag(string $errorBag, array<array-key, mixed> $rules, mixed ...$params)
 * @method bool hasValidSignature(bool $absolute = true)
 * @method bool hasValidRelativeSignature()
 * @method bool hasValidSignatureWhileIgnoring(array<int, string>|Closure $ignoreQuery = [], bool $absolute = true)
 * @method bool hasValidRelativeSignatureWhileIgnoring(array<int, string>|Closure $ignoreQuery = [])
 * @method bool inertia() Registered as a macro by Hypervel\Inertia\InertiaServiceProvider.
 *
 * @implements ArrayAccess<array-key, mixed>
 */
class Request extends SymfonyRequest implements Arrayable, ArrayAccess
{
    use Concerns\CanBePrecognitive;
    use Concerns\InteractsWithContentTypes;
    use Concerns\InteractsWithFlashData;
    use Concerns\InteractsWithInput;
    use Conditionable;
    use Macroable;

    /**
     * Forwarded-header parameter mapping.
     */
    protected const array FORWARDED_PARAMS = [
        self::HEADER_X_FORWARDED_FOR => 'for',
        self::HEADER_X_FORWARDED_HOST => 'host',
        self::HEADER_X_FORWARDED_PROTO => 'proto',
        self::HEADER_X_FORWARDED_PORT => 'host',
    ];

    /**
     * Mapping of trusted-header bitmask flags to header names.
     */
    protected const array TRUSTED_HEADERS = [
        self::HEADER_FORWARDED => 'FORWARDED',
        self::HEADER_X_FORWARDED_FOR => 'X_FORWARDED_FOR',
        self::HEADER_X_FORWARDED_HOST => 'X_FORWARDED_HOST',
        self::HEADER_X_FORWARDED_PROTO => 'X_FORWARDED_PROTO',
        self::HEADER_X_FORWARDED_PORT => 'X_FORWARDED_PORT',
        self::HEADER_X_FORWARDED_PREFIX => 'X_FORWARDED_PREFIX',
    ];

    /**
     * Normalized HeaderBag keys for direct reads. Keep the original names above for conflict messages.
     */
    private const array TRUSTED_HEADER_KEYS = [
        self::HEADER_X_FORWARDED_FOR => 'x-forwarded-for',
        self::HEADER_X_FORWARDED_HOST => 'x-forwarded-host',
        self::HEADER_X_FORWARDED_PROTO => 'x-forwarded-proto',
        self::HEADER_X_FORWARDED_PORT => 'x-forwarded-port',
        self::HEADER_X_FORWARDED_PREFIX => 'x-forwarded-prefix',
    ];

    /**
     * The timestamp when the server started processing the request.
     */
    protected float $startedAtTimestamp;

    /**
     * The raw query string and its normalized form, from the last normalization.
     *
     * @var null|array{0: mixed, 1: null|string}
     */
    protected ?array $normalizedQueryString = null;

    /**
     * The decoded JSON content for the request.
     *
     * @var null|InputBag<*>
     */
    protected ?InputBag $json = null;

    /**
     * All of the converted files for the request.
     *
     * @var null|array<array-key, null|array<mixed>|UploadedFile>
     */
    protected ?array $convertedFiles = null;

    /** @var null|array<array-key, mixed> */
    private ?array $convertedFilesSource = null;

    /**
     * The user resolver callback.
     */
    protected ?Closure $userResolver = null;

    /**
     * The default user resolver callback.
     */
    protected static ?Closure $defaultUserResolver = null;

    /**
     * The route resolver callback.
     */
    protected ?Closure $routeResolver = null;

    /**
     * The cached "Accept" header value.
     */
    protected ?string $cachedAcceptHeader = null;

    /**
     * Trusted proxy IP addresses / CIDR ranges for the current request.
     *
     * Stored per-instance instead of on Symfony's process-global statics so
     * concurrent Swoole coroutines don't share trusted request configuration.
     *
     * @var string[]
     */
    protected array $trustedProxiesValue = [];

    /**
     * The last remote address and its match against this request's trusted proxies.
     *
     * @var null|array{string, bool}
     */
    protected ?array $trustedProxyMatch = null;

    /**
     * Bitmask of trusted forwarded-headers for the current request.
     */
    protected int $trustedHeaderSetValue = -1;

    /**
     * Compiled trusted-host regex patterns for the current request.
     *
     * @var string[]
     */
    protected array $trustedHostPatternsValue = [];

    /**
     * Memoized cache of host strings that matched a trusted pattern.
     *
     * @var string[]
     */
    protected array $trustedHostsValue = [];

    /**
     * The latest header inputs, client IP, inferred scheme and parsed values per header type.
     *
     * @var array<int, array{?string, ?string, ?string, ?bool, list<string>}>
     */
    protected array $trustedValuesCacheValue = [];

    /**
     * The raw host and its validated form, from the last successful validation.
     *
     * @var null|array{0: string, 1: string}
     */
    protected ?array $validatedHostValue = null;

    /**
     * One-shot flag preventing duplicate "Suspicious Host" exceptions per request.
     */
    protected bool $isHostValidValue = true;

    /**
     * One-shot flag preventing duplicate "ConflictingHeaders" exceptions per request.
     */
    protected bool $isForwardedValidValue = true;

    /**
     * Transport URI associated with a precomputed path.
     */
    protected ?string $transportRequestUri = null;

    /**
     * Raw accessors for Symfony's hooked request bag properties.
     *
     * @var array<string, ReflectionProperty>
     */
    private static array $baseRequestProperties = [];

    /**
     * An empty bag that a request with no input of that kind copies.
     *
     * @var InputBag<*>
     */
    private static InputBag $emptyInputBag;

    /**
     * An empty bag that a request without attributes copies.
     */
    private static ParameterBag $emptyParameterBag;

    /**
     * An empty bag that a request without files copies.
     */
    private static FileBag $emptyFileBag;

    // Request::capture() is omitted because the Swoole bridge creates each request.

    /**
     * Create a request, optionally reusing headers and path data prepared by the transport.
     *
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $request
     * @param array<string, mixed> $attributes
     * @param array<array-key, mixed> $cookies
     * @param array<array-key, mixed> $files
     * @param array<string, mixed> $server
     */
    public function __construct(
        array $query = [],
        array $request = [],
        array $attributes = [],
        array $cookies = [],
        array $files = [],
        array $server = [],
        mixed $content = null,
        ?HeaderBag $headers = null,
        ?string $pathInfo = null,
    ) {
        if ($headers === null) {
            parent::__construct($query, $request, $attributes, $cookies, $files, $server, $content);

            return;
        }

        $this->initializeWithHeaderBag(
            $query,
            $request,
            $attributes,
            $cookies,
            $files,
            $server,
            $content,
            $headers,
            $pathInfo,
        );
    }

    /**
     * Initialize the request data.
     *
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $request
     * @param array<string, mixed> $attributes
     * @param array<array-key, mixed> $cookies
     * @param array<array-key, mixed> $files
     * @param array<string, mixed> $server
     */
    #[Override]
    public function initialize(array $query = [], array $request = [], array $attributes = [], array $cookies = [], array $files = [], array $server = [], $content = null): void
    {
        $this->startedAtTimestamp = (float) ($server['REQUEST_TIME_FLOAT'] ?? microtime(true));

        $server['REQUEST_TIME_FLOAT'] ??= $this->startedAtTimestamp;
        $server['REQUEST_TIME'] ??= (int) $this->startedAtTimestamp;

        parent::initialize($query, $request, $attributes, $cookies, $files, $server, $content);

        $this->json = null;
        $this->convertedFiles = $this->convertedFilesSource = null;
        $this->transportRequestUri = null;

        $this->trustedProxiesValue = [];
        $this->trustedHeaderSetValue = -1;
        $this->trustedHostPatternsValue = [];
        $this->trustedHostsValue = [];
        $this->resetTrustedRequestCaches();
    }

    /**
     * Initialize request bags while retaining headers already normalized by the transport.
     *
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $request
     * @param array<string, mixed> $attributes
     * @param array<array-key, mixed> $cookies
     * @param array<array-key, mixed> $files
     * @param array<string, mixed> $server
     */
    protected function initializeWithHeaderBag(
        array $query,
        array $request,
        array $attributes,
        array $cookies,
        array $files,
        array $server,
        mixed $content,
        HeaderBag $headers,
        ?string $pathInfo,
    ): void {
        $fresh = static::class === self::class && ! isset($this->startedAtTimestamp);
        $this->startedAtTimestamp = (float) ($server['REQUEST_TIME_FLOAT'] ?? microtime(true));

        $server['REQUEST_TIME_FLOAT'] ??= $this->startedAtTimestamp;
        $server['REQUEST_TIME'] ??= (int) $this->startedAtTimestamp;

        // The bags are written raw, which skips Symfony's public-property deprecation hook.
        // Most of them are empty on most requests, and a copy of an empty bag skips its constructor.
        $properties = self::$baseRequestProperties ?: self::initializeRequestProperties();
        $properties['request']->setRawValue($this, $request === [] ? clone self::$emptyInputBag : new InputBag($request));
        $properties['query']->setRawValue($this, $query === [] ? clone self::$emptyInputBag : new InputBag($query));
        $properties['attributes']->setRawValue($this, $attributes === [] ? clone self::$emptyParameterBag : new ParameterBag($attributes));
        $properties['cookies']->setRawValue($this, $cookies === [] ? clone self::$emptyInputBag : new InputBag($cookies));
        $properties['files']->setRawValue($this, $files === [] ? clone self::$emptyFileBag : new FileBag($files));
        $properties['server']->setRawValue($this, new ServerBag($server));
        $properties['headers']->setRawValue($this, $headers);

        $this->content = $content;
        $this->pathInfo = $pathInfo;
        $this->transportRequestUri = $pathInfo === null ? null : (string) $server['REQUEST_URI'];

        if ($fresh) {
            return;
        }

        $this->json = null;
        $this->convertedFiles = $this->convertedFilesSource = null;
        $this->languages = null;
        $this->charsets = null;
        $this->encodings = null;
        $this->acceptableContentTypes = null;
        $this->requestUri = null;
        $this->baseUrl = null;
        $this->basePath = null;
        $this->method = null;
        $this->format = null;

        $this->trustedProxiesValue = [];
        $this->trustedHeaderSetValue = -1;
        $this->trustedHostPatternsValue = [];
        $this->trustedHostsValue = [];
        $this->resetTrustedRequestCaches();
    }

    /**
     * Prepare the raw bag accessors and empty bags shared by requests.
     *
     * @return array<string, ReflectionProperty>
     */
    private static function initializeRequestProperties(): array
    {
        $properties = [];

        foreach (['request', 'query', 'attributes', 'cookies', 'files', 'server', 'headers'] as $name) {
            $properties[$name] = new ReflectionProperty(SymfonyRequest::class, $name);
        }

        self::$emptyInputBag = new InputBag;
        self::$emptyParameterBag = new ParameterBag;
        self::$emptyFileBag = new FileBag;

        return self::$baseRequestProperties = $properties;
    }

    /**
     * Return the precomputed transport path unless middleware rewrote its URI.
     */
    #[Override]
    public function getPathInfo(): string
    {
        if ($this->transportRequestUri !== null) {
            if ($this->server->get('REQUEST_URI') !== $this->transportRequestUri) {
                $this->pathInfo = null;
            }

            $this->transportRequestUri = null;
        }

        return parent::getPathInfo();
    }

    /**
     * Create a new HTTP request from PHP superglobals.
     *
     * @throws RuntimeException always — superglobals don't exist in Swoole workers
     */
    #[Unsupported('Access the current request through dependency injection or request().')]
    public static function createFromGlobals(): never
    {
        throw new RuntimeException('Request::createFromGlobals() is not supported in Hypervel. Requests are created from Swoole request objects.');
    }

    /**
     * Set the trusted proxies on the current request.
     *
     * @param array<int, string> $proxies
     */
    public static function setTrustedProxies(array $proxies, int $trustedHeaderSet): void
    {
        // Keep Symfony's static API, but write to the current coroutine request
        // so concurrent requests never share proxy trust configuration.
        $request = RequestContext::getOrNull();

        if (! $request instanceof self) {
            return;
        }

        // Resolve by value so references in the caller's list cannot change trust behind the request's caches.
        $resolved = [];
        $includePrivateRanges = false;

        foreach ($proxies as $key => $proxy) {
            if ($proxy === 'REMOTE_ADDR') {
                $proxy = $request->server->get('REMOTE_ADDR');

                if ($proxy === null) {
                    continue;
                }
            } elseif ($proxy === 'PRIVATE_SUBNETS' || $proxy === 'private_ranges') {
                $includePrivateRanges = true;

                continue;
            }

            $resolved[$key] = $proxy;
        }

        if ($includePrivateRanges) {
            $resolved = array_merge($resolved, IpUtils::PRIVATE_RANGES);
        } elseif (count($resolved) !== count($proxies)) {
            $resolved = array_values($resolved);
        }

        $request->trustedProxiesValue = $resolved;
        $request->trustedHeaderSetValue = $trustedHeaderSet;
        $request->resetTrustedRequestCaches();
    }

    /**
     * Get the trusted proxies for the current request.
     *
     * @return string[]
     */
    public static function getTrustedProxies(): array
    {
        $request = RequestContext::getOrNull();

        return $request instanceof self ? $request->trustedProxiesValue : [];
    }

    /**
     * Get the trusted-header bitmask for the current request.
     */
    public static function getTrustedHeaderSet(): int
    {
        $request = RequestContext::getOrNull();

        return $request instanceof self ? $request->trustedHeaderSetValue : -1;
    }

    /**
     * Set the trusted host patterns for the current request.
     *
     * @param array<int, string> $hostPatterns
     */
    public static function setTrustedHosts(array $hostPatterns): void
    {
        $request = RequestContext::getOrNull();

        if (! $request instanceof self) {
            return;
        }

        $request->trustedHostPatternsValue = array_map(
            fn ($hostPattern) => sprintf('{%s}i', $hostPattern),
            $hostPatterns,
        );
        $request->trustedHostsValue = [];
        $request->resetTrustedRequestCaches();
    }

    /**
     * Get the trusted host patterns for the current request.
     *
     * @return string[]
     */
    public static function getTrustedHosts(): array
    {
        $request = RequestContext::getOrNull();

        return $request instanceof self ? $request->trustedHostPatternsValue : [];
    }

    /**
     * Return the Request instance.
     *
     * @return $this
     */
    public function instance(): static
    {
        return $this;
    }

    /**
     * Get when the server started processing the request.
     */
    public function startedAt(): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp($this->startedAtTimestamp);
    }

    /**
     * Get the request start time in Unix seconds with microsecond precision.
     */
    public function startedAtTimestamp(): float
    {
        return static::class === self::class
            ? round($this->startedAtTimestamp, 6)
            : $this->startedAt()->getPreciseTimestamp(6) / 1_000_000;
    }

    /**
     * Get the request method.
     */
    public function method(): string
    {
        return $this->getMethod();
    }

    /**
     * Get a URI instance for the request.
     */
    public function uri(): Uri
    {
        return Uri::of($this->fullUrl());
    }

    /**
     * Get the root URL for the application.
     */
    public function root(): string
    {
        return rtrim($this->getSchemeAndHttpHost() . $this->getBaseUrl(), '/');
    }

    /**
     * Get the URL (no query string) for the request.
     */
    public function url(): string
    {
        // Avoid normalizing a query string only to discard it. Subclasses may override getUri().
        if (static::class === self::class) {
            return rtrim($this->getSchemeAndHttpHost() . $this->getBaseUrl() . $this->getPathInfo(), '/');
        }

        return rtrim(preg_replace('/\?.*/', '', $this->getUri()) ?? throw new RuntimeException(preg_last_error_msg()), '/');
    }

    /**
     * Get the full URL for the request.
     */
    public function fullUrl(): string
    {
        if (! $query = $this->getQueryString()) {
            return $this->url();
        }

        $path = $this->getBaseUrl() . $this->getPathInfo();
        $url = static::class === self::class ? rtrim($this->getSchemeAndHttpHost() . $path, '/') : $this->url();

        return $url . ($path === '/' ? '/?' : '?') . $query;
    }

    /**
     * Get the full URL for the request with the added query string parameters.
     *
     * @param array<array-key, mixed> $query
     */
    public function fullUrlWithQuery(array $query): string
    {
        $question = $this->getBaseUrl() . $this->getPathInfo() === '/' ? '/?' : '?';

        return count($this->query()) > 0
            ? $this->url() . $question . Arr::query(array_merge($this->query(), $query))
            : $this->fullUrl() . $question . Arr::query($query);
    }

    /**
     * Get the full URL for the request without the given query string parameters.
     *
     * @param array<int, string>|string $keys
     */
    public function fullUrlWithoutQuery(array|string $keys): string
    {
        $query = Arr::except($this->query(), $keys);

        $question = $this->getBaseUrl() . $this->getPathInfo() === '/' ? '/?' : '?';

        return count($query) > 0
            ? $this->url() . $question . Arr::query($query)
            : $this->url();
    }

    /**
     * Get the current path info for the request.
     */
    public function path(): string
    {
        $pattern = trim($this->getPathInfo(), '/');

        return $pattern === '' ? '/' : $pattern;
    }

    /**
     * Get the current decoded path info for the request.
     */
    public function decodedPath(): string
    {
        return rawurldecode($this->path());
    }

    /**
     * Get a segment from the URI (1 based index).
     */
    public function segment(int $index, ?string $default = null): ?string
    {
        return Arr::get($this->segments(), $index - 1, $default);
    }

    /**
     * Get all of the segments for the request path.
     *
     * @return list<string>
     */
    public function segments(): array
    {
        $segments = explode('/', $this->decodedPath());

        return array_values(array_filter($segments, function ($value) {
            return $value !== '';
        }));
    }

    /**
     * Determine if the current request URI matches a pattern.
     */
    public function is(mixed ...$patterns): bool
    {
        // Global middleware runs this per request, so the path is decoded once
        // for the whole list rather than per pattern, and matched without
        // wrapping the patterns in a Collection. Resolving it lazily also keeps
        // Collection::contains()'s behavior of never touching the subject when
        // there is nothing to match against.
        if ($patterns === []) {
            return false;
        }

        $path = $this->decodedPath();

        foreach ($patterns as $pattern) {
            if (Str::is($pattern, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the route name matches a given pattern.
     */
    public function routeIs(mixed ...$patterns): bool
    {
        return $this->route() && $this->route()->named(...$patterns);
    }

    /**
     * Determine if the current request URL and query string match a pattern.
     */
    public function fullUrlIs(mixed ...$patterns): bool
    {
        // See is(). The empty check matters more here: rebuilding the URL
        // resolves the host, which validates it and can throw, so an empty
        // pattern list has to stay the no-op Collection::contains() made it.
        if ($patterns === []) {
            return false;
        }

        $url = $this->fullUrl();

        foreach ($patterns as $pattern) {
            if (Str::is($pattern, $url)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the host name.
     */
    public function host(): string
    {
        return $this->getHost();
    }

    /**
     * Get the HTTP host being requested.
     */
    public function httpHost(): string
    {
        return $this->getHttpHost();
    }

    /**
     * Get the scheme and HTTP host.
     */
    public function schemeAndHttpHost(): string
    {
        return $this->getSchemeAndHttpHost();
    }

    /**
     * Rebuild a redirect URL with this request's host or return null if the origin differs.
     *
     * @internal
     */
    public function sameOriginUrl(string $url, bool $validateScheme = true, bool $validatePort = true): ?string
    {
        if (preg_match('/[\\\\\x00-\x20\x7F]/', $url) === 1) {
            return null;
        }

        try {
            $target = Uri::of($url);
        } catch (InvalidArgumentException) {
            return null;
        }

        $current = Uri::of($this->getSchemeAndHttpHost());
        $currentHost = $current->host();

        if ($currentHost === null
            || $target->host() !== $currentHost
            || ($validateScheme && $target->scheme() !== $current->scheme())
            || ($validatePort && $target->port() !== $current->port())) {
            return null;
        }

        return (string) $target->withUser(null)->withHost($currentHost);
    }

    /**
     * Determine if the request is the result of an AJAX call.
     */
    public function ajax(): bool
    {
        return $this->isXmlHttpRequest();
    }

    /**
     * Determine if the request is the result of a PJAX call.
     */
    public function pjax(): bool
    {
        return $this->headers->get('X-PJAX') === 'true';
    }

    /**
     * Determine if the request is the result of a prefetch call.
     */
    public function prefetch(): bool
    {
        $mozillaPurpose = $this->server->get('HTTP_X_MOZ');

        if ($mozillaPurpose !== null && strcasecmp($mozillaPurpose, 'prefetch') === 0) {
            return true;
        }

        $headers = $this->headers->all();
        $purpose = $headers['purpose'][0] ?? null;

        if ($purpose !== null && strcasecmp($purpose, 'prefetch') === 0) {
            return true;
        }

        $securePurpose = $headers['sec-purpose'][0] ?? null;

        return $securePurpose !== null && strcasecmp(trim(explode(';', $securePurpose, 2)[0]), 'prefetch') === 0;
    }

    /**
     * Determine if the request is over HTTPS.
     */
    public function secure(): bool
    {
        return $this->isSecure();
    }

    /**
     * Get the client IP address.
     */
    public function ip(): ?string
    {
        return $this->getClientIp();
    }

    /**
     * Get the client IP addresses.
     *
     * @return list<null|string>
     */
    public function ips(): array
    {
        return $this->getClientIps();
    }

    /**
     * Get the network of the client IP address.
     */
    public function ipNetwork(): ?string
    {
        return ($ip = $this->ip()) === null ? null : IpAddress::network($ip);
    }

    /**
     * Get the client IP addresses.
     *
     * @return list<null|string>
     */
    #[Override]
    public function getClientIps(): array
    {
        $ip = $this->server->get('REMOTE_ADDR');

        if (! $this->isFromTrustedProxy()) {
            return [$ip];
        }

        return $this->getTrustedValues(self::HEADER_X_FORWARDED_FOR, $ip) ?: [$ip];
    }

    /**
     * Return the root URL from which this request is executed.
     */
    #[Override]
    public function getBaseUrl(): string
    {
        $trustedPrefix = '';

        if ($this->isFromTrustedProxy()
            && $trustedPrefixValues = $this->getTrustedValues(self::HEADER_X_FORWARDED_PREFIX)) {
            $trustedPrefix = rtrim($trustedPrefixValues[0], '/');

            // Match Symfony's guard against non-path prefixes that could alter generated URL hosts.
            if ($trustedPrefix !== '' && preg_match('#^/(?!/)[^\s\\\?\#]*+$#D', $trustedPrefix) !== 1) {
                $trustedPrefix = '';
            }
        }

        return $trustedPrefix . $this->getBaseUrlReal();
    }

    /**
     * Get the normalized query string.
     */
    #[Override]
    public function getQueryString(): ?string
    {
        $raw = $this->server->get('QUERY_STRING');

        // Building a full URL normalizes the query string more than once, so the result is kept for its raw value.
        if ($this->normalizedQueryString === null || $this->normalizedQueryString[0] !== $raw) {
            $this->normalizedQueryString = [$raw, parent::getQueryString()];
        }

        return $this->normalizedQueryString[1];
    }

    /**
     * Return the port on which the request is made.
     */
    #[Override]
    public function getPort(): int|string|null
    {
        $trustedProxy = $this->isFromTrustedProxy();

        if ($trustedProxy && $host = $this->getTrustedValues(self::HEADER_X_FORWARDED_PORT)) {
            $host = $host[0];
        } elseif ($trustedProxy && $host = $this->getTrustedValues(self::HEADER_X_FORWARDED_HOST)) {
            $host = $host[0];
        } elseif (! $host = $this->headers->get('host')) {
            return $this->server->get('SERVER_PORT');
        }

        if (str_starts_with($host, '[')) {
            $closingBracketPosition = strrpos($host, ']');
            $pos = strpos($host, ':', $closingBracketPosition === false ? 0 : $closingBracketPosition);
        } else {
            $pos = strrpos($host, ':');
        }

        if ($pos !== false && $port = substr($host, $pos + 1)) {
            return (int) $port;
        }

        return $this->getScheme() === 'https' ? 443 : 80;
    }

    /**
     * Determine whether the request is secure.
     */
    #[Override]
    public function isSecure(): bool
    {
        if ($this->isFromTrustedProxy()
            && $proto = $this->getTrustedValues(self::HEADER_X_FORWARDED_PROTO)) {
            return in_array(strtolower($proto[0]), ['https', 'on', 'ssl', '1'], true);
        }

        $https = $this->server->get('HTTPS');

        return $https && (! is_string($https) || strtolower($https) !== 'off');
    }

    /**
     * Return the host name.
     */
    #[Override]
    public function getHost(): string
    {
        if ($this->isFromTrustedProxy() && $host = $this->getTrustedValues(self::HEADER_X_FORWARDED_HOST)) {
            $host = $host[0];
        } else {
            $host = $this->headers->get('host') ?: $this->server->get('SERVER_NAME') ?: $this->server->get('SERVER_ADDR', '');
        }

        // The host is read several times per request, so a validated result is kept for its raw value.
        // Changing the trusted proxies or hosts clears it.
        if ($this->validatedHostValue !== null && $this->validatedHostValue[0] === $host) {
            return $this->validatedHostValue[1];
        }

        $rawHost = $host;
        $host = strtolower(preg_replace('/:\d+$/', '', trim($host)) ?? throw new RuntimeException(preg_last_error_msg()));

        if ($host && ! static::isHostValid($host)) {
            if (! $this->isHostValidValue) {
                return '';
            }
            $this->isHostValidValue = false;

            throw new SuspiciousOperationException(sprintf('Invalid Host "%s".', $host));
        }

        if (count($this->trustedHostPatternsValue) > 0) {
            if (in_array($host, $this->trustedHostsValue, true)) {
                $this->validatedHostValue = [$rawHost, $host];

                return $host;
            }

            foreach ($this->trustedHostPatternsValue as $pattern) {
                if (preg_match($pattern, $host)) {
                    $this->trustedHostsValue[] = $host;
                    $this->validatedHostValue = [$rawHost, $host];

                    return $host;
                }
            }

            if (! $this->isHostValidValue) {
                return '';
            }
            $this->isHostValidValue = false;

            throw new SuspiciousOperationException(sprintf('Untrusted Host "%s".', $host));
        }

        $this->validatedHostValue = [$rawHost, $host];

        return $host;
    }

    /**
     * Determine whether this request originated from a trusted proxy.
     */
    #[Override]
    public function isFromTrustedProxy(): bool
    {
        if ($this->trustedProxiesValue === []) {
            return false;
        }

        $address = $this->server->get('REMOTE_ADDR', '');

        if ($this->trustedProxyMatch === null || $this->trustedProxyMatch[0] !== $address) {
            $this->trustedProxyMatch = [$address, IpUtils::checkIp($address, $this->trustedProxiesValue)];
        }

        return $this->trustedProxyMatch[1];
    }

    /**
     * Get the client user agent.
     */
    public function userAgent(): ?string
    {
        return $this->headers->get('User-Agent');
    }

    /**
     * Get the content types accepted by the request.
     */
    #[Override]
    public function getAcceptableContentTypes(): array
    {
        $currentAcceptHeader = $this->headers->get('Accept');

        if ($this->cachedAcceptHeader !== $currentAcceptHeader) {
            // Flush acceptable content types so Symfony re-calculates them...
            $this->acceptableContentTypes = null;
            $this->cachedAcceptHeader = $currentAcceptHeader;
        }

        return parent::getAcceptableContentTypes();
    }

    /**
     * Merge new input into the current request's input array.
     *
     * @param array<array-key, mixed> $input
     * @return $this
     */
    public function merge(array $input): static
    {
        return tap($this, function (Request $request) use ($input): void {
            $request->getInputSource()
                ->replace((new Collection($input))->reduce(
                    function (array $requestInput, mixed $value, int|string $key): array {
                        Arr::set($requestInput, $key, $value);

                        return $requestInput;
                    },
                    $this->getInputSource()->all()
                ));
        });
    }

    /**
     * Merge new input into the request's input, but only when that key is missing from the request.
     *
     * @param array<array-key, mixed> $input
     * @return $this
     */
    public function mergeIfMissing(array $input): static
    {
        return $this->merge(
            (new Collection($input))
                ->filter(fn ($value, $key) => $this->missing($key))
                ->toArray()
        );
    }

    /**
     * Replace the input values for the current request.
     *
     * @param array<array-key, mixed> $input
     * @return $this
     */
    public function replace(array $input): static
    {
        $this->getInputSource()->replace($input);

        return $this;
    }

    /**
     * Get the JSON payload for the request.
     *
     * @return ($key is null ? InputBag<*> : mixed)
     */
    public function json(?string $key = null, mixed $default = null): mixed
    {
        if (! isset($this->json)) {
            $content = $this->getContent();

            $this->json = new InputBag((array) json_decode(trim($content) === '' ? '[]' : $content, true));
        }

        if (is_null($key)) {
            return $this->json;
        }

        return data_get($this->json->all(), $key, $default);
    }

    /**
     * Share the decoded JSON bag with post() when importing a request.
     *
     * @internal
     */
    public function initializeJsonInput(): void
    {
        if (static::class !== self::class) {
            // Subclasses may customize decoding or keep a reference to the original request bag.
            $this->request->replace($this->json()->all());
            $this->setJson($this->request);

            return;
        }

        $properties = self::$baseRequestProperties ?: self::initializeRequestProperties();
        $properties['request']->setRawValue($this, $this->json());
    }

    /**
     * Get the input source for the request.
     *
     * @return InputBag<*>
     */
    protected function getInputSource(): InputBag
    {
        if ($this->isJson()) {
            return $this->json();
        }

        return in_array($this->getRealMethod(), ['GET', 'HEAD']) ? $this->query : $this->request;
    }

    /**
     * Create a new request instance from the given request.
     */
    public static function createFrom(self $from, ?self $to = null): static
    {
        $request = $to ?: new static;

        $files = array_filter($from->files->all());

        $request->initialize(
            $from->query->all(),
            $from->request->all(),
            $from->attributes->all(),
            $from->cookies->all(),
            $files,
            $from->server->all(),
            $from->getContent()
        );

        $request->headers->replace($from->headers->all());

        $request->setRequestLocale($from->getLocale());

        $request->setDefaultRequestLocale($from->getDefaultLocale());

        // A form request may change its input during validation. Keep the JSON and POST
        // bags linked within the copy without letting it change the original request.
        if ($from->json !== null || $from::class !== self::class || $request::class !== self::class) {
            $json = $from->json();
            $request->setJson($json === $from->request ? $request->request : clone $json);
        }

        if ($from->hasSession()) {
            $request->setHypervelSession($from->session());
        }

        $request->setUserResolver($from->getUserResolver());

        $request->setRouteResolver($from->getRouteResolver());

        $request->copyTrustedStateFrom($from);

        /** @var static $request */
        return $request;
    }

    /**
     * Create a Hypervel request from a Symfony instance.
     */
    public static function createFromBase(SymfonyRequest $request): static
    {
        $newRequest = new static(
            $request->query->all(), $request->request->all(), $request->attributes->all(),
            $request->cookies->all(), (new static)->filterFiles($request->files->all()) ?? [], $request->server->all()
        );

        $newRequest->headers->replace($request->headers->all());

        $newRequest->content = $request->content;

        if ($newRequest->isJson()) {
            $newRequest->initializeJsonInput();
        }

        if ($request instanceof self) {
            $newRequest->copyTrustedStateFrom($request);
        }

        return $newRequest;
    }

    /**
     * Duplicate the request with the given parameters.
     *
     * @param null|array<array-key, mixed> $query
     * @param null|array<array-key, mixed> $request
     * @param null|array<string, mixed> $attributes
     * @param null|array<array-key, mixed> $cookies
     * @param null|array<array-key, mixed> $files
     * @param null|array<string, mixed> $server
     */
    #[Override]
    public function duplicate(?array $query = null, ?array $request = null, ?array $attributes = null, ?array $cookies = null, ?array $files = null, ?array $server = null): static
    {
        // Symfony takes null to mean keep the files and an empty array to mean clear them.
        $files = $this->filterFiles($files) ?? ($files === null ? null : []);
        $duplicate = parent::duplicate($query, $request, $attributes, $cookies, $files, $server);
        $duplicate->transportRequestUri = null;

        if ($request !== null && $this->json === $this->request) {
            $duplicate->json = $duplicate->request;
        }

        return $duplicate;
    }

    /**
     * Clone the current request.
     */
    #[Override]
    public function __clone(): void
    {
        $sharesRequestBag = $this->json === $this->request;
        parent::__clone();

        if ($this->json !== null) {
            $this->json = $sharesRequestBag ? $this->request : clone $this->json;
        }

        $this->convertedFiles = $this->convertedFilesSource = null;

        // Symfony's duplicate() clones the request internally, so this covers
        // both direct clone calls and duplicate() without duplicating reset code.
        $this->resetTrustedRequestCaches();
    }

    /**
     * Copy trusted request configuration from another request.
     */
    protected function copyTrustedStateFrom(self $from): void
    {
        $this->trustedProxiesValue = $from->trustedProxiesValue;
        $this->trustedHeaderSetValue = $from->trustedHeaderSetValue;
        $this->trustedHostPatternsValue = $from->trustedHostPatternsValue;
        $this->trustedHostsValue = $from->trustedHostsValue;

        // Copy configuration only. Parsed forwarded values and one-shot
        // exception flags belong to this distinct request object's lifecycle.
        $this->resetTrustedRequestCaches();
    }

    /**
     * Reset the trusted-values cache and one-shot exception flags.
     */
    protected function resetTrustedRequestCaches(): void
    {
        $this->trustedProxyMatch = null;
        $this->trustedValuesCacheValue = [];
        $this->validatedHostValue = null;
        $this->isHostValidValue = true;
        $this->isForwardedValidValue = true;
    }

    /**
     * Return the real base URL without the trusted reverse proxy prefix.
     */
    protected function getBaseUrlReal(): string
    {
        // Symfony keeps this helper private, but getBaseUrl() needs the same
        // unprefixed value before adding any trusted X-Forwarded-Prefix.
        return $this->baseUrl ??= $this->prepareBaseUrl();
    }

    /**
     * Avoid caching the request URI before middleware can rewrite it on servers without a front controller.
     */
    #[Override]
    protected function prepareBaseUrl(): string
    {
        if ($this->server->get('SCRIPT_FILENAME', '') === '' && $this->server->get('SCRIPT_NAME', '') === '') {
            return '';
        }

        return parent::prepareBaseUrl();
    }

    /**
     * Parse the trusted forwarded-header values for the requested type.
     *
     * @return list<string>
     */
    protected function getTrustedValues(int $type, ?string $ip = null): array
    {
        $headers = $this->headers->all();
        $header = ($this->trustedHeaderSetValue & $type)
            ? ($headers[self::TRUSTED_HEADER_KEYS[$type]][0] ?? null)
            : null;
        $forwarded = ($this->trustedHeaderSetValue & self::HEADER_FORWARDED) && isset(self::FORWARDED_PARAMS[$type])
            ? ($headers['forwarded'][0] ?? null)
            : null;

        if ($header === null && $forwarded === null) {
            return [];
        }

        $cached = $this->trustedValuesCacheValue[$type] ?? null;

        // Only a port inferred from a Forwarded host depends on the current scheme.
        if ($cached !== null
            && $cached[0] === $header
            && $cached[1] === $forwarded
            && $cached[2] === $ip
            && ($cached[3] === null || $cached[3] === $this->isSecure())
        ) {
            return $cached[4];
        }

        $clientValues = [];
        $forwardedValues = [];
        $inferredSecure = null;

        if ($header !== null) {
            foreach (explode(',', $header) as $value) {
                $clientValues[] = ($type === self::HEADER_X_FORWARDED_PORT ? '0.0.0.0:' : '') . trim($value);
            }
        }

        if ($forwarded !== null) {
            $parts = HeaderUtils::split($forwarded, ',;=');
            $param = self::FORWARDED_PARAMS[$type];

            foreach ($parts as $subParts) {
                if (null === $value = HeaderUtils::combine($subParts)[$param] ?? null) {
                    continue;
                }

                if ($type === self::HEADER_X_FORWARDED_PORT) {
                    if (str_ends_with($value, ']') || false === $value = strrchr($value, ':')) {
                        $inferredSecure ??= $this->isSecure();
                        $value = $inferredSecure ? ':443' : ':80';
                    }
                    $value = '0.0.0.0' . $value;
                }

                $forwardedValues[] = $value;
            }
        }

        if ($ip !== null) {
            $clientValues = $this->normalizeAndFilterClientIps($clientValues, $ip);
            $forwardedValues = $this->normalizeAndFilterClientIps($forwardedValues, $ip);
        }

        if ($forwardedValues === $clientValues || ! $clientValues) {
            $values = $forwardedValues;
        } elseif (! $forwardedValues) {
            $values = $clientValues;
        } elseif (! $this->isForwardedValidValue) {
            $values = $ip !== null ? ['0.0.0.0', $ip] : [];
        } else {
            $this->isForwardedValidValue = false;

            throw new ConflictingHeadersException(sprintf(
                'The request has both a trusted "%s" header and a trusted "%s" header, conflicting with each other.'
                . ' You should either configure your proxy to remove one of them,'
                . ' or configure your project to distrust the offending one.',
                self::TRUSTED_HEADERS[self::HEADER_FORWARDED],
                self::TRUSTED_HEADERS[$type],
            ));
        }

        $this->trustedValuesCacheValue[$type] = [$header, $forwarded, $ip, $inferredSecure, $values];

        return $values;
    }

    /**
     * Normalize and filter trusted client IPs.
     *
     * @param list<string> $clientIps
     * @return list<string>
     */
    protected function normalizeAndFilterClientIps(array $clientIps, string $ip): array
    {
        if (! $clientIps) {
            return [];
        }

        $clientIps[] = $ip;
        $firstTrustedIp = null;

        foreach ($clientIps as $key => $clientIp) {
            if (str_starts_with($clientIp, '[')) {
                $index = strpos($clientIp, ']', 1);

                // Leave an unclosed bracket for validation. Truncating it can produce a different valid IP.
                if ($index !== false) {
                    $clientIps[$key] = $clientIp = substr($clientIp, 1, $index - 1);
                }
            } elseif (($index = strpos($clientIp, ':')) !== false && str_contains($clientIp, '.')) {
                // An IPv6 address with an embedded IPv4 address has more than one colon.
                if (strpos($clientIp, ':', $index + 1) === false) {
                    $clientIps[$key] = $clientIp = substr($clientIp, 0, $index);
                }
            }

            if (! filter_var($clientIp, FILTER_VALIDATE_IP)) {
                unset($clientIps[$key]);

                continue;
            }

            if (IpUtils::checkIp($clientIp, $this->trustedProxiesValue)) {
                unset($clientIps[$key]);
                $firstTrustedIp ??= $clientIp;
            }
        }

        // @phpstan-ignore return.type (the connecting address is a trusted proxy, so one address is always kept)
        return $clientIps ? array_reverse($clientIps) : [$firstTrustedIp];
    }

    /**
     * Validate a host string per Symfony's URL-spec rules.
     */
    protected static function isHostValid(string $host): bool
    {
        if ($host[0] === '[') {
            return $host[-1] === ']'
                && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);
        }

        if (preg_match('/\.[0-9]++\.?$/D', $host)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_NULL_ON_FAILURE) !== null;
        }

        return preg_replace('/[-a-zA-Z0-9_]++\.?/', '', $host) === '';
    }

    /**
     * Filter the given array of files, removing any empty values.
     */
    protected function filterFiles(mixed $files): mixed
    {
        if (! $files) {
            return null;
        }

        foreach ($files as $key => $file) {
            if (is_array($file)) {
                $files[$key] = $this->filterFiles($files[$key]);
            }

            if (empty($files[$key])) {
                unset($files[$key]);
            }
        }

        return $files;
    }

    /**
     * Determine if the request has an attached session.
     *
     * @phpstan-assert-if-true SymfonySessionDecorator $this->session
     */
    #[Override]
    public function hasSession(bool $skipIfUninitialized = false): bool
    {
        return $this->session instanceof SymfonySessionDecorator;
    }

    /**
     * Get the Symfony session decorator for the request.
     *
     * @throws SessionNotFoundException
     */
    #[Override]
    public function getSession(): SessionInterface
    {
        return $this->hasSession()
            ? $this->session
            : throw new SessionNotFoundException;
    }

    /**
     * Get the session associated with the request.
     *
     * @return Session
     *
     * @throws RuntimeException
     */
    public function session()
    {
        if (! $this->hasSession()) {
            throw new RuntimeException('Session store not set on request.');
        }

        return $this->session->store;
    }

    /**
     * Set the session instance on the request.
     *
     * @param Session $session
     */
    public function setHypervelSession($session): void
    {
        $this->session = new SymfonySessionDecorator($session);
    }

    /**
     * Set the locale for the request instance.
     */
    public function setRequestLocale(string $locale): void
    {
        $this->locale = $locale;
    }

    /**
     * Set the default locale for the request instance.
     */
    public function setDefaultRequestLocale(string $locale): void
    {
        $this->defaultLocale = $locale;
    }

    /**
     * Get the user making the request.
     */
    public function user(?string $guard = null): mixed
    {
        return call_user_func($this->getUserResolver(), $guard);
    }

    /**
     * Get the route handling the request.
     *
     * @return ($param is null ? null|Route : mixed)
     */
    public function route(?string $param = null, mixed $default = null): mixed
    {
        $route = call_user_func($this->getRouteResolver());

        if (is_null($route) || is_null($param)) {
            return $route;
        }

        if ($route->hasParameters()) {
            return $route->parameter($param, $default);
        }

        // Fall back to snapshotted parameters — used when the request is
        // inspected after its coroutine has ended (e.g. in test assertions
        // after MakesHttpRequests::call() returns from its waiter coroutine)
        return Arr::get($this->attributes->get('_route_params', []), $param, $default);
    }

    /**
     * Get a unique fingerprint for the request / route / IP address.
     *
     * @throws RuntimeException
     */
    public function fingerprint(): string
    {
        if (! $route = $this->route()) {
            throw new RuntimeException('Unable to generate fingerprint. Route unavailable.');
        }

        return hash('xxh128', implode('|', array_merge(
            $route->methods(),
            [$route->getDomain(), $route->uri(), $this->ip()]
        )));
    }

    /**
     * Set the JSON payload for the request.
     *
     * @param InputBag<*> $json
     * @return $this
     */
    public function setJson(InputBag $json): static
    {
        $this->json = $json;

        return $this;
    }

    /**
     * Get the user resolver callback.
     */
    public function getUserResolver(): Closure
    {
        return $this->userResolver ?? static::$defaultUserResolver ?? function () {
        };
    }

    /**
     * Set the user resolver callback.
     *
     * @return $this
     */
    public function setUserResolver(Closure $callback): static
    {
        $this->userResolver = $callback;

        return $this;
    }

    /**
     * Set the default user resolver callback.
     *
     * The callback persists for the worker lifetime and applies to every
     * request without an instance-specific user resolver.
     */
    #[BootOnly]
    public static function setDefaultUserResolver(Closure $callback): void
    {
        static::$defaultUserResolver = $callback;
    }

    /**
     * Get the route resolver callback.
     */
    public function getRouteResolver(): Closure
    {
        return $this->routeResolver ?: function () {
        };
    }

    /**
     * Set the route resolver callback.
     *
     * @return $this
     */
    public function setRouteResolver(Closure $callback): static
    {
        $this->routeResolver = $callback;

        return $this;
    }

    /**
     * Get all of the input and files for the request.
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return $this->all();
    }

    /**
     * Determine if the given offset exists.
     */
    public function offsetExists(mixed $offset): bool
    {
        $route = $this->route();

        return Arr::has(
            $this->all() + ($route ? $route->parameters() : []),
            $offset
        );
    }

    /**
     * Get the value at the given offset.
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->__get(is_int($offset) ? (string) $offset : $offset);
    }

    /**
     * Set the value at the given offset.
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        // @phpstan-ignore argument.type (an input is not appended to)
        $this->getInputSource()->set(is_int($offset) ? (string) $offset : $offset, $value);
    }

    /**
     * Remove the value at the given offset.
     */
    public function offsetUnset(mixed $offset): void
    {
        $this->getInputSource()->remove(is_int($offset) ? (string) $offset : $offset);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$formats = null;
        static::$httpMethodParameterOverride = false;
        static::$allowedHttpMethodOverride = null;
        static::$defaultUserResolver = null;

        // Symfony keeps the factory slot private, so reset it through the inherited setter.
        static::setFactory(null);
        static::flushMacros();
    }

    /**
     * Check if an input element is set on the request.
     */
    public function __isset(string $key): bool
    {
        return ! is_null($this->__get($key));
    }

    /**
     * Get an input element from the request.
     */
    public function __get(string $key): mixed
    {
        return Arr::get($this->all(), $key, fn () => $this->route($key));
    }
}
