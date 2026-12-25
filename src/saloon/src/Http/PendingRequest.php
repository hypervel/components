<?php

declare(strict_types=1);

namespace Hypervel\Saloon\Http;

use Closure;
use DateInterval;
use DateTimeInterface;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Hypervel\Http\Client\Response as HttpResponse;
use Hypervel\Saloon\Cache\Contracts\Cacheable;
use Hypervel\Saloon\Cache\Exceptions\CachingException;
use Hypervel\Saloon\Contracts\Authenticator;
use Hypervel\Saloon\Contracts\Body\MergeableBody;
use Hypervel\Saloon\Contracts\FakeResponse;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Exceptions\InvalidResponseClassException;
use Hypervel\Saloon\Exceptions\PendingRequestException;
use Hypervel\Saloon\Exceptions\Request\FatalRequestException;
use Hypervel\Saloon\Http\PendingRequest\BootPlugins;
use Hypervel\Saloon\Repositories\ArrayRepository;
use Hypervel\Saloon\Repositories\Body\MultipartBodyRepository;
use Hypervel\Saloon\Traits\Auth\AuthenticatesRequests;
use Hypervel\Saloon\Traits\Body\HasBody;
use Hypervel\Saloon\Traits\HasDebugging;
use Hypervel\Saloon\Traits\RequestProperties\HasRequestProperties;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Macroable;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use SensitiveParameter;
use UnitEnum;

use function array_diff_key;
use function array_filter;
use function array_keys;
use function array_merge;
use function array_replace;
use function class_exists;
use function implode;
use function in_array;
use function is_a;
use function sprintf;
use function strcasecmp;
use function stripos;
use function strtolower;

/** @template-covariant TDto = mixed */
class PendingRequest
{
    use AuthenticatesRequests {
        authenticate as protected setAuthenticator;
    }
    use Conditionable;
    use HasBody;
    use HasDebugging;
    use HasRequestProperties {
        // HasHeaders must funnel public writes through these two methods for redirect protection.
        withHeaders as protected addHeaders;
        replaceHeaders as protected replaceRequestHeaders;
        withQueryParameters as protected addQueryParameters;
        withoutQueryParameters as protected removeQueryParameters;
        withQueryString as protected replaceQueryString;
        withUrlParameters as protected addUrlParameters;
    }
    use Macroable;

    /**
     * The HTTP method used by the operation.
     */
    protected Method $method;

    /**
     * The absolute URL override.
     */
    protected ?string $url;

    /**
     * The finalized request URI.
     */
    protected ?UriInterface $uri = null;

    /**
     * The prepared request body.
     */
    protected ?StreamInterface $preparedBody = null;

    /**
     * Whether the operation body has been prepared.
     */
    protected bool $bodyPrepared = false;

    /**
     * The body offset at the start of the transport attempt.
     */
    protected ?int $attemptBodyOffset = null;

    /**
     * The final application-owned PSR request.
     */
    protected ?RequestInterface $psrRequest = null;

    /**
     * The final PSR request observers.
     *
     * @var list<Closure(RequestInterface, PendingRequest<TDto>): void>
     */
    protected array $psrRequestObservers = [];

    /**
     * The header names restricted to the request's origin.
     *
     * @var array<string, true>
     */
    protected array $authenticationHeaderNames = [];

    /**
     * Whether header writes belong to an authenticator.
     */
    protected bool $authenticating = false;

    /**
     * The dedicated transport authentication option.
     *
     * @var null|array{0: string, 1: string, 2?: string}
     */
    protected ?array $transportAuthentication = null;

    /**
     * The dedicated client certificate option.
     *
     * @var null|array{0: string, 1: string}|string
     */
    protected array|string|null $certificate = null;

    /**
     * The response supplied by request middleware or a mock client.
     */
    protected ?FakeResponse $fakeResponse = null;

    /**
     * Whether the connector and request plugins are booting.
     */
    protected bool $bootingPlugins = false;

    /** @var array<array-key, mixed> Connector values that still serve as URL query fallbacks. */
    private array $queryFallbacks = [];

    /**
     * Create a side-effect-free pending request.
     *
     * @param Connector<mixed> $connector
     * @param Request<TDto> $request
     */
    public function __construct(
        protected Connector $connector,
        protected Request $request,
    ) {
        $this->method = $request->method();
        $this->url = $request->url();
        $this->urlParameters = $request->urlParameters();
        $headers = array_merge($connector->headers(), $request->headers());

        // Plugins and authenticators match header names case-insensitively, so headers written as a list such as
        // ['Accept: application/json'] are rejected here with a clear message instead of failing inside them.
        HeaderNormalizer::ensureValidNames($headers);

        $this->headerRepository = new ArrayRepository($headers);
        $connectorQuery = $connector->queryParameters();
        $requestQuery = $request->queryParameters();
        $this->queryRepository = new ArrayRepository(array_replace($connectorQuery, $requestQuery));

        if ($connectorQuery !== [] && $connector->prefersUrlQuery()) {
            $this->queryFallbacks = array_diff_key($connectorQuery, $requestQuery);
        }

        $this->queryString = $request->queryString();
        $this->optionRepository = new ArrayRepository($this->mergeOptionLayers(
            $connector->options(),
            $request->options(),
        ));
        $this->delay = $request->delayMilliseconds() ?? $connector->delayMilliseconds();

        $connectorBody = $connector->copyDefaultBodyRepository();
        $requestBody = $request->copyBodyRepository();

        if ($connectorBody !== null && $requestBody !== null && ! $connectorBody instanceof $requestBody) {
            throw new PendingRequestException('Connector and request body types must be the same.');
        }

        $this->bodyRepository = $requestBody ?? $connectorBody;

        if ($connectorBody instanceof MergeableBody && $requestBody instanceof MergeableBody) {
            $this->bodyRepository = $connectorBody->merge($requestBody->all());
        }

        $this->cookies = $request->cookies();
        $this->retryPolicy = $request->retryPolicy() ?? $connector->retryPolicy();
        $this->authenticator = $request->authenticator() ?? $connector->authenticator();
    }

    /**
     * Get the connector.
     *
     * @return Connector<mixed>
     */
    public function connector(): Connector
    {
        return $this->connector;
    }

    /**
     * Get the request.
     *
     * @return Request<TDto>
     */
    public function request(): Request
    {
        return $this->request;
    }

    /**
     * Get the HTTP method.
     */
    public function method(): Method
    {
        return $this->method;
    }

    /**
     * Change the HTTP method used by the operation.
     *
     * @return $this
     */
    public function withMethod(Method $method): static
    {
        $this->method = $method;

        return $this;
    }

    /**
     * Get the absolute URL override.
     */
    public function url(): ?string
    {
        return $this->url;
    }

    /**
     * Replace the connector base URL and request endpoint for this operation.
     *
     * @return $this
     */
    public function withUrl(string $url): static
    {
        $this->uri = null;
        $this->url = $url;

        return $this;
    }

    /**
     * Specify the URL parameters and invalidate the finalized URI.
     *
     * @param array<array-key, mixed> $parameters
     * @return $this
     */
    public function withUrlParameters(array $parameters = []): static
    {
        $this->uri = null;
        $this->addUrlParameters($parameters);

        return $this;
    }

    /**
     * Get the final request URI.
     */
    public function uri(): UriInterface
    {
        if ($this->uri !== null) {
            return $this->uri;
        }

        $uri = $this->url !== null
            ? UrlResolver::resolve('', UrlResolver::expand($this->url, $this->urlParameters), false)
            : UrlResolver::resolve(
                UrlResolver::expand($this->connector->resolveBaseUrl(), $this->urlParameters),
                UrlResolver::expand($this->request->resolveEndpoint(), $this->urlParameters),
                $this->request->allowsBaseUrlOverride() ?? $this->connector->allowsBaseUrlOverride(),
            );
        $query = $this->queryString();

        return UrlResolver::withQuery(
            $query === null ? $uri : $uri->withQuery($query),
            $this->queryParameters(),
            $this->queryFallbacks,
        );
    }

    /**
     * Finalize the request URI after ordinary request middleware.
     *
     * @internal
     */
    public function finalizeUri(): static
    {
        $this->uri = $this->uri();

        return $this;
    }

    /**
     * Add query parameters to the request.
     *
     * @param array<string, mixed> $parameters
     * @return $this
     */
    public function withQueryParameters(array $parameters): static
    {
        $this->uri = null;
        $this->addQueryParameters($parameters);

        if ($this->queryFallbacks !== []) {
            $this->queryFallbacks = array_diff_key($this->queryFallbacks, $parameters);
        }

        return $this;
    }

    /**
     * Remove query parameters and invalidate the finalized URI.
     *
     * Only values added through the query parameter methods are removed. Values embedded in the base URL, endpoint
     * or raw query string are unchanged.
     *
     * @param array<int, string>|string $keys
     * @return $this
     */
    public function withoutQueryParameters(array|string $keys): static
    {
        $this->uri = null;
        $this->removeQueryParameters($keys);

        return $this;
    }

    /**
     * Replace the raw query string and invalidate the finalized URI.
     */
    public function withQueryString(string $query): static
    {
        $this->uri = null;

        return $this->replaceQueryString($query);
    }

    /**
     * Authenticate the pending request.
     *
     * The authenticator is applied immediately, except while plugins boot: it is then applied once every plugin has
     * booted.
     *
     * @return $this
     */
    public function authenticate(Authenticator $authenticator): static
    {
        $this->setAuthenticator($authenticator);

        // A later plugin may still change the URL or headers the authenticator reads, such as an API version in the
        // host, so applyAuthentication() applies the selected authenticator after the plugins boot.
        if (! $this->bootingPlugins) {
            $this->setAuthentication($authenticator);
        }

        return $this;
    }

    /**
     * Apply the selected authenticator.
     *
     * @internal
     */
    public function applyAuthentication(): static
    {
        if ($this->authenticator !== null) {
            $this->setAuthentication($this->authenticator);
        }

        return $this;
    }

    /**
     * Apply an authenticator while recording its header writes.
     */
    protected function setAuthentication(Authenticator $authenticator): void
    {
        $authenticating = $this->authenticating;
        $this->authenticating = true;

        try {
            $authenticator->set($this);
        } finally {
            $this->authenticating = $authenticating;
        }
    }

    /**
     * Boot the connector and request plugins.
     *
     * @internal
     */
    public function bootPlugins(): static
    {
        $this->bootingPlugins = true;

        try {
            (new BootPlugins)($this);
        } finally {
            $this->bootingPlugins = false;
        }

        return $this;
    }

    /**
     * Merge global or request middleware into this operation's own pipeline.
     *
     * @internal
     */
    public function mergeMiddleware(MiddlewarePipeline $middleware): static
    {
        $this->middleware()->merge($middleware);

        return $this;
    }

    /**
     * Execute the request middleware pipeline.
     *
     * @internal
     */
    public function executeRequestPipeline(): static
    {
        $this->middleware()->executeRequestPipeline($this);

        return $this;
    }

    /**
     * Execute the response middleware pipeline.
     *
     * @param Response<mixed> $response
     * @return Response<mixed>
     */
    public function executeResponsePipeline(Response $response): Response
    {
        return $this->middleware()->executeResponsePipeline($response);
    }

    /**
     * Execute the fatal exception middleware pipeline.
     */
    public function executeFatalPipeline(FatalRequestException $exception): void
    {
        $this->middleware()->executeFatalPipeline($exception);
    }

    /**
     * Prepare the request body after ordinary request middleware.
     *
     * @internal
     */
    public function prepareBody(): static
    {
        $repository = $this->bodyRepository();
        $this->preparedBody = $repository?->toStream();
        $this->bodyPrepared = true;

        // The boundary belongs to the materialized multipart repository, so its
        // content type cannot be supplied by a static body-trait boot hook.
        if (($contentType = $this->multipartContentType()) !== null) {
            $this->contentType($contentType);
        }

        $this->attemptBodyOffset = $this->streamOffset($this->preparedBody);

        return $this;
    }

    /**
     * Get the prepared request body.
     *
     * @internal
     */
    public function preparedBody(): ?StreamInterface
    {
        return $this->preparedBody;
    }

    /**
     * Add headers to the request.
     *
     * @param array<string, mixed> $headers
     * @return $this
     */
    public function withHeaders(array $headers): static
    {
        $this->recordAuthenticationHeaders($headers);
        $this->addHeaders($headers);

        return $this;
    }

    /**
     * Replace matching headers on the request.
     *
     * @param array<string, mixed> $headers
     * @return $this
     */
    public function replaceHeaders(array $headers): static
    {
        $this->recordAuthenticationHeaders($headers);
        $this->replaceRequestHeaders($headers);

        return $this;
    }

    /**
     * Record headers written during authentication, including unchanged values.
     *
     * @param array<string, mixed> $headers
     */
    protected function recordAuthenticationHeaders(array $headers): void
    {
        if ($this->authenticating) {
            foreach ($headers as $name => $value) {
                $this->authenticationHeaderNames[strtolower($name)] = true;
            }
        }
    }

    /**
     * Get the authentication header names.
     *
     * @return list<string>
     * @internal
     */
    public function authenticationHeaderNames(): array
    {
        return array_keys($this->authenticationHeaderNames);
    }

    /**
     * Set the dedicated transport authentication option.
     *
     * @param array{0: string, 1: string, 2?: string} $authentication
     * @return $this
     */
    public function setTransportAuthentication(#[SensitiveParameter] array $authentication): static
    {
        $this->transportAuthentication = $authentication;

        return $this;
    }

    /**
     * Get the dedicated transport authentication option.
     *
     * @return null|array{0: string, 1: string, 2?: string}
     */
    public function transportAuthentication(): ?array
    {
        return $this->transportAuthentication;
    }

    /**
     * Set the client certificate option.
     *
     * @return $this
     */
    public function setCertificate(string $path, #[SensitiveParameter] ?string $password = null): static
    {
        $this->certificate = $password === null ? $path : [$path, $password];

        return $this;
    }

    /**
     * Get the client certificate option.
     *
     * @return null|array{0: string, 1: string}|string
     */
    public function certificate(): array|string|null
    {
        return $this->certificate;
    }

    /**
     * Observe the final application-owned PSR request.
     *
     * @param callable(RequestInterface, PendingRequest<TDto>): void $observer
     * @return $this
     * @internal
     */
    public function observePsrRequest(callable $observer): static
    {
        $this->psrRequestObservers[] = $observer(...);

        return $this;
    }

    /**
     * Apply the connector and request PSR hooks.
     */
    public function handlePsrRequest(RequestInterface $request): RequestInterface
    {
        $request = $this->connector->handlePsrRequest($request, $this);

        return $this->request->handlePsrRequest($request, $this);
    }

    /**
     * Notify the final PSR request observers.
     *
     * @internal
     */
    public function notifyPsrRequestObservers(RequestInterface $request): void
    {
        foreach ($this->psrRequestObservers as $observer) {
            $observer($request, $this);
        }
    }

    /**
     * Create the PSR request before it reaches the HTTP client.
     *
     * The default cache key, a cached response and a fake response all need the request the PSR hooks
     * produce. The hooks run once: later calls return the same request.
     *
     * @internal
     */
    public function createPsrRequest(): RequestInterface
    {
        if ($this->psrRequest !== null) {
            return $this->psrRequest;
        }

        $this->finalizeUri();

        if (! $this->bodyPrepared) {
            $this->prepareBody();
        }

        $request = new PsrRequest(
            $this->method()->value,
            $this->uri(),
            HeaderNormalizer::normalize($this->headers()),
            $this->preparedBody,
        );
        $request = $this->handlePsrRequest($request);
        $this->notifyPsrRequestObservers($request);
        $this->setPsrRequest($request);

        return $request;
    }

    /**
     * Set the final application-owned PSR request.
     *
     * @return $this
     * @internal
     */
    public function setPsrRequest(RequestInterface $request): static
    {
        $this->psrRequest = $request;
        $this->attemptBodyOffset = $this->streamOffset($request->getBody());

        return $this;
    }

    /**
     * Get the captured PSR request, if the PSR hooks have run.
     *
     * @internal
     */
    public function capturedPsrRequest(): ?RequestInterface
    {
        return $this->psrRequest;
    }

    /**
     * Get the captured PSR request or create a logical snapshot.
     *
     * Before authoritative capture, the snapshot does not run PSR hooks or
     * observers. It materializes the body from its repository instead of
     * reusing a prepared stream, though caller-owned streams may be shared.
     */
    public function toPsrRequest(): RequestInterface
    {
        if ($this->psrRequest !== null) {
            return $this->psrRequest;
        }

        $repository = $this->bodyRepository();
        $headers = $this->headers();

        if (($contentType = $this->multipartContentType()) !== null) {
            $headers = array_filter(
                $headers,
                static fn (string $name): bool => strcasecmp($name, 'Content-Type') !== 0,
                ARRAY_FILTER_USE_KEY,
            );
            $headers['Content-Type'] = $contentType;
        }

        return new PsrRequest(
            $this->method()->value,
            $this->uri(),
            HeaderNormalizer::normalize($headers),
            $repository?->toStream(),
        );
    }

    /**
     * Restore the attempt body before another attempt.
     *
     * @internal
     */
    public function restoreAttemptBody(): bool
    {
        $stream = $this->psrRequest?->getBody() ?? $this->preparedBody;

        if ($stream === null) {
            return true;
        }

        if (! $stream->isSeekable() || $this->attemptBodyOffset === null) {
            return false;
        }

        $stream->seek($this->attemptBodyOffset);

        return true;
    }

    // setBody() is not included: the body methods change the body, and defaultBodyRepository() supplies a custom
    // repository. See DIFFERENCES.md.

    /**
     * Set the fake response.
     *
     * @return $this
     */
    public function setFakeResponse(?FakeResponse $fakeResponse): static
    {
        $this->fakeResponse = $fakeResponse;

        return $this;
    }

    /**
     * Get the fake response.
     */
    public function fakeResponse(): ?FakeResponse
    {
        return $this->fakeResponse;
    }

    // hasFakeResponse() is not included: compare fakeResponse() with null.

    // isAsynchronous() and setAsynchronous() are not included: every pending request is sent synchronously, and pools
    // send concurrently through coroutines. See DIFFERENCES.md.

    /**
     * Validate the request's caching configuration.
     *
     * @internal
     */
    public function validateCachingConfiguration(): static
    {
        if ($this->request->usesCachingControls() && $this->cacheableResource() === null) {
            throw new CachingException(sprintf(
                'The request or connector must implement [%s] when using request cache controls.',
                Cacheable::class,
            ));
        }

        return $this;
    }

    /**
     * Determine if this operation is cacheable.
     *
     * @internal
     */
    public function isCacheable(): bool
    {
        $methods = $this->request->resolveCacheableMethods()
            ?? $this->connector->resolveCacheableMethods();

        return $this->cacheableResource() !== null
            && $this->request->cachingEnabled()
            && in_array($this->method(), $methods, true);
    }

    /**
     * Determine if the matching cache entry should be invalidated.
     *
     * @internal
     */
    public function shouldInvalidateCache(): bool
    {
        return $this->request->shouldInvalidateCache();
    }

    /**
     * Get the cache duration.
     *
     * @internal
     */
    public function cacheFor(): DateInterval|DateTimeInterface|int
    {
        return $this->cacheableResource()?->cacheFor()
            ?? throw new CachingException('The pending request is not cacheable.');
    }

    /**
     * Get the selected cache store.
     *
     * @internal
     */
    public function cacheStore(): UnitEnum|string|null
    {
        $requestStore = $this->request instanceof Cacheable ? $this->request->cacheStore() : null;

        if ($requestStore !== null) {
            return $requestStore;
        }

        return $this->connector instanceof Cacheable ? $this->connector->cacheStore() : null;
    }

    /**
     * Resolve the custom cache key.
     *
     * @internal
     */
    public function resolveCacheKey(): ?string
    {
        return $this->request->resolveCacheKey($this)
            ?? $this->connector->resolveCacheKey($this);
    }

    /**
     * Determine whether cached responses for this operation may be shared across tenants.
     *
     * @internal
     */
    public function sharesCacheAcrossTenants(): bool
    {
        return $this->cacheableResource()?->resolveSharesCacheAcrossTenants() ?? false;
    }

    /**
     * Resolve the request or connector that owns cache duration and storage.
     *
     * @return null|(Cacheable&Connector<mixed>)|(Cacheable&Request<TDto>)
     */
    protected function cacheableResource(): ?Cacheable
    {
        if ($this->request instanceof Cacheable) {
            return $this->request;
        }

        return $this->connector instanceof Cacheable ? $this->connector : null;
    }

    /**
     * Create the response selected by this operation.
     *
     * @return Response<TDto>
     * @internal
     */
    public function createResponse(HttpResponse $response, RequestInterface $request): Response
    {
        $saloonResponse = Response::fromResponse($response, $this, $request);
        $responseClass = $this->resolveResponseClass($saloonResponse);

        return $responseClass === null
            ? $saloonResponse
            : $responseClass::fromResponse($saloonResponse, $this, $request);
    }

    /**
     * Resolve the custom response class.
     *
     * @param Response<mixed> $response
     * @return null|class-string<Response>
     */
    public function resolveResponseClass(Response $response): ?string
    {
        $class = $this->request->resolveResponseClass($response)
            ?? $this->connector->resolveResponseClass($response);

        if ($class !== null && (! class_exists($class) || ! is_a($class, Response::class, true))) {
            throw new InvalidResponseClassException;
        }

        return $class;
    }

    /**
     * Get the current offset of a seekable stream.
     */
    protected function streamOffset(?StreamInterface $stream): ?int
    {
        return $stream !== null && $stream->isSeekable() ? $stream->tell() : null;
    }

    /**
     * Resolve the multipart content type unless the caller provided one with a boundary.
     */
    protected function multipartContentType(): ?string
    {
        $repository = $this->bodyRepository();

        if (! $repository instanceof MultipartBodyRepository) {
            return null;
        }

        // A content type without a boundary, such as a connector's JSON default or one kept from the body format
        // the request used before attach(), cannot describe a multipart body, so it is replaced.
        foreach (HeaderNormalizer::normalize($this->headers()) as $name => $value) {
            if (strcasecmp($name, 'Content-Type') === 0 && stripos(implode(', ', (array) $value), 'boundary=') !== false) {
                return null;
            }
        }

        return $repository->contentType();
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
