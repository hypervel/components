<?php

declare(strict_types=1);

namespace Hypervel\Saloon;

use Closure;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Http\Client\Concerns\MergesRequestOptions;
use Hypervel\Http\Client\ConnectionException;
use Hypervel\Http\Client\Response as HttpResponse;
use Hypervel\RateLimiter\AdmissionPolicy;
use Hypervel\RateLimiter\Contracts\Decision;
use Hypervel\RateLimiter\Cooldown;
use Hypervel\RateLimiter\CooldownResult;
use Hypervel\RateLimiter\Limiter;
use Hypervel\RateLimiter\LimitResult;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Saloon\Cache\CacheKey;
use Hypervel\Saloon\Cache\Data\CachedResponse;
use Hypervel\Saloon\Data\RecordedResponse;
use Hypervel\Saloon\Data\RetryPolicy;
use Hypervel\Saloon\Events\SendingSaloonRequest;
use Hypervel\Saloon\Events\SentSaloonRequest;
use Hypervel\Saloon\Exceptions\BodyException;
use Hypervel\Saloon\Exceptions\Request\FatalRequestException;
use Hypervel\Saloon\Exceptions\Request\RequestException;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Faking\Fixture;
use Hypervel\Saloon\Http\Faking\MockClient;
use Hypervel\Saloon\Http\Faking\MockResponse;
use Hypervel\Saloon\Http\MiddlewarePipeline;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Http\Sender;
use Hypervel\Saloon\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Saloon\RateLimit\Exceptions\RateLimitReachedException;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Sleep;
use InvalidArgumentException;

use function array_values;
use function intdiv;
use function sprintf;

class SaloonManager
{
    use MergesRequestOptions;

    /**
     * The middleware applied to every Saloon request.
     */
    protected MiddlewarePipeline $middleware;

    /**
     * The cache scope resolver.
     *
     * @var null|Closure(PendingRequest): ?string
     */
    protected ?Closure $cacheScopeResolver = null;

    /**
     * The internal tenancy integration adapter.
     */
    protected ?TenancyIntegration $tenancy = null;

    /**
     * The tests-only fixture path override.
     */
    protected ?string $fixturePath = null;

    /**
     * The tests-only missing fixture behavior override.
     */
    protected ?bool $throwOnMissingFixtures = null;

    /**
     * The tests-only global mock client.
     */
    protected ?MockClient $mockClient = null;

    /**
     * Create the Saloon manager.
     */
    public function __construct(
        protected Sender $sender,
        protected CacheFactory $cache,
        protected RateLimiter $rateLimiter,
        protected ConfigRepository $config,
        protected Dispatcher $events,
    ) {
        $this->middleware = new MiddlewarePipeline;
    }

    /**
     * Send a request through a connector.
     *
     * @template TDto
     * @param Request<TDto> $request
     * @return Response<TDto>
     */
    public function send(Connector $connector, Request $request, ?MockClient $mockClient = null): Response
    {
        $attempt = 0;
        $mockClient ??= $request->mockClient() ?? $this->mockClient;

        while (true) {
            ++$attempt;

            $pendingRequest = $this->createPendingRequest($connector, $request);

            if ($this->events->hasListeners(SendingSaloonRequest::class)) {
                $this->events->dispatch(new SendingSaloonRequest($pendingRequest));
            }

            $pendingRequest
                ->finalizeUri()
                ->prepareBody()
                ->validateCachingConfiguration();

            // Snapshot connection selection and transport options once. Later
            // policy hooks inspect the finalized operation; Sender still reads
            // its URI, headers, cookies, and prepared body directly.
            $transport = $this->sender->resolveTransport($pendingRequest);

            $response = null;
            $responseFromSender = false;
            $cacheRepository = null;
            $cacheKey = null;
            $fixture = null;

            // The cache is read before the mock client is matched, so a hit consumes no mock response or fixture. A
            // fake supplied by request middleware bypasses the cache.
            if ($pendingRequest->fakeResponse() === null
                && $mockClient?->shouldBypassResponseCache() !== true
                && $pendingRequest->isCacheable()) {
                [$cacheRepository, $cacheKey] = $this->resolveCache($pendingRequest, $transport);

                if ($pendingRequest->shouldInvalidateCache()) {
                    $cacheRepository->forget($cacheKey);
                } else {
                    $cachedResponse = $cacheRepository->get($cacheKey);

                    if ($cachedResponse instanceof CachedResponse) {
                        $psrRequest = $pendingRequest->createPsrRequest();
                        $response = $pendingRequest
                            ->createResponse(new HttpResponse($cachedResponse->toPsrResponse()), $psrRequest)
                            ->setCached(true);
                    }
                }
            }

            if ($response === null && $pendingRequest->fakeResponse() === null && $mockClient !== null) {
                $matchedResponse = $mockClient->match($pendingRequest);

                if ($matchedResponse instanceof Fixture) {
                    $fixture = $matchedResponse;
                    $matchedResponse = $matchedResponse->getMockResponse();
                }

                $pendingRequest->setFakeResponse($matchedResponse);
            }

            if ($response === null && $pendingRequest->fakeResponse() === null) {
                $this->enforceRateLimits($pendingRequest);
            }

            $exceptionWasThrown = false;

            try {
                if ($response === null) {
                    // Fake responses stand in for a send, so they wait for the delay too. Cache hits send nothing.
                    $this->sleepMilliseconds($pendingRequest->delayMilliseconds() ?? 0);

                    if (($fakeResponse = $pendingRequest->fakeResponse()) !== null) {
                        if (($exception = $fakeResponse->getException($pendingRequest)) !== null) {
                            throw $exception;
                        }

                        $psrRequest = $pendingRequest->createPsrRequest();
                        $response = $pendingRequest
                            ->createResponse(new HttpResponse($fakeResponse->createPsrResponse()), $psrRequest)
                            ->setMocked($fakeResponse instanceof MockResponse)
                            ->setFakeResponse($fakeResponse);
                    } else {
                        $response = $this->sender->send($pendingRequest, $transport);
                        $responseFromSender = true;
                    }
                }

                if ($responseFromSender && $fixture !== null) {
                    $fixture->store(RecordedResponse::fromResponse($response));
                }

                if ($responseFromSender) {
                    $this->recordRateLimitCooldowns($pendingRequest, $response);
                }

                // The response is copied as it arrived, so a cache hit runs response middleware once, as a send does.
                $cacheableResponse = $cacheRepository !== null && ! $response->isCached() && ! $response->failed()
                    ? CachedResponse::fromResponse($response)
                    : null;

                // A cache hit sends nothing, so mock client assertions do not count it.
                if (! $response->isCached()) {
                    $mockClient?->recordResponse($response);
                }

                if ($this->events->hasListeners(SentSaloonRequest::class)) {
                    $this->events->dispatch(new SentSaloonRequest($pendingRequest, $response));
                }

                $response = $pendingRequest->executeResponsePipeline($response);
                $exception = $response->toException();

                if ($exception === null) {
                    // Response middleware rejects a response by throwing or by replacing it with one that
                    // fails, and a rejected response must not be served to later calls.
                    if ($cacheableResponse !== null && ! $response->failed()) {
                        $cacheRepository->put($cacheKey, $cacheableResponse, $pendingRequest->cacheFor());
                    }

                    return $response;
                }
            } catch (ConnectionException|FatalRequestException $exception) {
                // A fake response may throw the fatal exception itself to simulate a failed connection.
                if ($exception instanceof ConnectionException) {
                    $exception = new FatalRequestException($exception, $pendingRequest);
                }

                $pendingRequest->executeFatalPipeline($exception);
            } catch (RequestException $exception) {
                $exceptionWasThrown = true;
            }

            $retryPolicy = $pendingRequest->retryPolicy() ?? new RetryPolicy;
            $maximumAttempts = $retryPolicy->maximumAttempts();
            $shouldRetry = $attempt < $maximumAttempts
                && ($retryPolicy->when === null || ($retryPolicy->when)($exception, $pendingRequest));

            if (! $shouldRetry) {
                if ($exception instanceof FatalRequestException
                    || $exceptionWasThrown
                    || ($retryPolicy->throw && $maximumAttempts > 1)) {
                    throw $exception;
                }

                // @phpstan-ignore return.type (only a fatal request has no response, and it was thrown above)
                return $response;
            }

            if (! $pendingRequest->restoreAttemptBody()) {
                throw new BodyException(
                    'The request body is not seekable and cannot be retried safely.',
                    previous: $exception,
                );
            }

            $this->sleepMilliseconds($retryPolicy->delayFor($attempt, $exception));
        }
    }

    /**
     * Prepare a request for sending through a connector.
     *
     * The pending request has run its plugins, authenticator, boot hooks and request middleware, in that order. It
     * has not been finalized, matched against mock responses or sent.
     *
     * Middleware is registered on the operation's own pipeline in this order: global middleware, plugin middleware,
     * middleware added by the connector's boot method, the request's middleware, then middleware added by the
     * request's boot method. Connectors are read-only, so connector middleware is registered from the boot method and
     * still runs before the request's.
     *
     * @template TDto
     * @param Request<TDto> $request
     * @return PendingRequest<TDto>
     */
    public function createPendingRequest(Connector $connector, Request $request): PendingRequest
    {
        $pendingRequest = new PendingRequest($connector, $request);
        $pendingRequest
            ->mergeMiddleware($this->middleware)
            ->bootPlugins()
            ->applyAuthentication();
        $connector->boot($pendingRequest);
        $pendingRequest->mergeMiddleware($request->middleware());
        $request->boot($pendingRequest);

        return $pendingRequest->executeRequestPipeline();
    }

    /**
     * Inspect a connector or request rate limit without consuming it.
     *
     * @return ($policy is Cooldown ? CooldownResult : LimitResult)
     */
    public function inspectRateLimit(Connector|Request $resource, AdmissionPolicy|Cooldown $policy): LimitResult|CooldownResult
    {
        return $this->rateLimiterFor($resource)->inspect($policy, $this->limiterNameFor($resource));
    }

    /**
     * Set the event dispatcher.
     *
     * On the shared manager, the dispatcher persists for the worker lifetime
     * and receives every subsequent Saloon request event.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function setEventDispatcher(Dispatcher $events): void
    {
        $this->events = $events;
    }

    /**
     * Get the global middleware pipeline.
     *
     * On the shared manager, middleware added to this pipeline persists for
     * the worker lifetime and affects every subsequent Saloon request.
     */
    public function middleware(): MiddlewarePipeline
    {
        return $this->middleware;
    }

    /**
     * Add responses to the global mock client, or replace it with the given client.
     *
     * The client persists on the manager until the test application
     * is destroyed or `clearFake()` is called.
     *
     * @param array<array-key, callable(PendingRequest): (Fixture|MockResponse)|Fixture|MockResponse>|MockClient $responses
     */
    #[TestsOnly(whenShared: true)]
    public function fake(array|MockClient $responses = []): MockClient
    {
        if ($responses instanceof MockClient) {
            return $this->mockClient = $responses;
        }

        ($this->mockClient ??= new MockClient)->addResponses($responses);

        return $this->mockClient;
    }

    /**
     * Get the global mock client.
     */
    public function mockClient(): ?MockClient
    {
        return $this->mockClient;
    }

    /**
     * Clear the global mock client.
     *
     * On the shared manager, this immediately removes the recorder for every
     * subsequent Saloon request in the worker.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function clearFake(): static
    {
        $this->mockClient = null;

        return $this;
    }

    /**
     * Assert that a matching request was sent.
     */
    public function assertSent(string|callable $value): void
    {
        ($this->mockClient ?? new MockClient)->assertSent($value);
    }

    /**
     * Assert that no matching request was sent.
     */
    public function assertNotSent(string|callable $value): void
    {
        ($this->mockClient ?? new MockClient)->assertNotSent($value);
    }

    /**
     * Assert that requests were sent in order.
     *
     * @param list<callable|string> $callbacks
     */
    public function assertSentInOrder(array $callbacks): void
    {
        ($this->mockClient ?? new MockClient)->assertSentInOrder($callbacks);
    }

    /**
     * Assert that nothing was sent.
     */
    public function assertNothingSent(): void
    {
        ($this->mockClient ?? new MockClient)->assertNothingSent();
    }

    /**
     * Assert the number of recorded requests.
     *
     * @param null|class-string<Request> $requestClass
     */
    public function assertSentCount(int $count, ?string $requestClass = null): void
    {
        ($this->mockClient ?? new MockClient)->assertSentCount($count, $requestClass);
    }

    // The plugin's deprecated record(), stopRecording(), isRecording(), recordResponse(), getRecordedResponses() and
    // getLastRecordedResponse() are not included: recorded() lists the responses recorded by the active mock client,
    // and the SentSaloonRequest event observes every sent response. See DIFFERENCES.md.

    /**
     * Register the cache scope resolver.
     *
     * On the shared manager, the callback persists for the worker lifetime
     * and affects every subsequently cached Saloon request.
     *
     * @param null|Closure(PendingRequest): ?string $resolver
     */
    #[BootOnly(whenShared: true)]
    public function resolveCacheScopeUsing(?Closure $resolver): static
    {
        $this->cacheScopeResolver = $resolver;

        return $this;
    }

    /**
     * Resolve the cache scope for the request.
     */
    public function resolveCacheScope(PendingRequest $pendingRequest): ?string
    {
        return $this->cacheScopeResolver !== null
            ? ($this->cacheScopeResolver)($pendingRequest)
            : null;
    }

    /**
     * Set the internal tenancy integration adapter.
     *
     * On the shared manager, the adapter persists for the worker lifetime
     * and contributes the active tenant dimension to cached Saloon requests.
     *
     * @internal
     */
    #[BootOnly(whenShared: true)]
    public function useTenancyIntegration(?TenancyIntegration $tenancy): void
    {
        $this->tenancy = $tenancy;
    }

    /**
     * Clear the cached response for a request without sending it.
     *
     * The request is prepared as it is for sending, through its plugins, boot methods and middleware, so the same
     * store, key and scope are resolved. Sending listeners do not run.
     */
    public function clearCache(Connector $connector, Request $request): void
    {
        $pendingRequest = $this->createPendingRequest($connector, $request)
            ->finalizeUri()
            ->prepareBody()
            ->validateCachingConfiguration();

        [$repository, $key] = $this->resolveCache($pendingRequest, $this->sender->resolveTransport($pendingRequest));

        $repository->forget($key);
    }

    /**
     * Set the fixture storage path.
     *
     * The override persists on the manager until the test application
     * is destroyed.
     */
    #[TestsOnly(whenShared: true)]
    public function fixturePath(string $path): static
    {
        $this->fixturePath = $path;

        return $this;
    }

    /**
     * Get the fixture storage path.
     */
    public function getFixturePath(): string
    {
        return $this->fixturePath
            ?? $this->config->string(
                'saloon.fixtures.path',
                static fn (): string => base_path('tests/Fixtures/Saloon'),
            );
    }

    /**
     * Configure missing fixture behavior.
     *
     * The override persists on the manager until the test application
     * is destroyed.
     */
    #[TestsOnly(whenShared: true)]
    public function throwOnMissingFixtures(bool $throw = true): static
    {
        $this->throwOnMissingFixtures = $throw;

        return $this;
    }

    /**
     * Determine if missing fixtures should throw.
     */
    public function throwsOnMissingFixtures(): bool
    {
        return $this->throwOnMissingFixtures
            ?? $this->config->boolean('saloon.fixtures.throw_on_missing', false);
    }

    /**
     * Sleep for a checked number of milliseconds.
     */
    protected function sleepMilliseconds(int $milliseconds): void
    {
        if ($milliseconds < 0 || $milliseconds > intdiv(PHP_INT_MAX, 1000)) {
            throw new InvalidArgumentException('The delay must be a representable non-negative number of milliseconds.');
        }

        if ($milliseconds > 0) {
            ConnectionResolver::releaseIdleConnections();
            Sleep::usleep($milliseconds * 1000);
        }
    }

    /**
     * Resolve the cache store and bounded key for an operation.
     *
     * @param array{connection: string, connectionOptions: array<string, mixed>, requestOptions: array<string, mixed>} $transport
     * @return array{CacheRepository, string}
     */
    protected function resolveCache(PendingRequest $pendingRequest, array $transport): array
    {
        $store = $pendingRequest->cacheStore() ?? $this->config->nullableString('saloon.cache.store', null);
        $repository = $this->cache->store($store);
        $appScope = $this->resolveCacheScope($pendingRequest);
        $tenantScope = $this->tenancy?->resolveCacheScope($pendingRequest);
        $scope = match (true) {
            $tenantScope === null => $appScope,
            $appScope === null => ['tenant' => $tenantScope],
            default => ['app' => $appScope, 'tenant' => $tenantScope],
        };

        $key = (new CacheKey)->make(
            $pendingRequest,
            $this->mergeOptionLayers(
                $transport['connectionOptions'],
                $transport['requestOptions'],
            ),
            $pendingRequest->resolveCacheKey(),
            $scope,
        );

        return [$repository, $key];
    }

    /**
     * Enforce connector and request rate limits before transport.
     */
    protected function enforceRateLimits(PendingRequest $pendingRequest): void
    {
        $this->enforceRateLimitsFor($pendingRequest, $pendingRequest->connector());
        $this->enforceRateLimitsFor($pendingRequest, $pendingRequest->request());
    }

    /**
     * Enforce one rate-limited resource.
     */
    protected function enforceRateLimitsFor(PendingRequest $pendingRequest, Connector|Request $resource): void
    {
        if (! $resource->usesRateLimits($pendingRequest)) {
            return;
        }

        $policies = array_values($resource->resolveRateLimitPolicies($pendingRequest));

        foreach ($policies as $policy) {
            if (! $policy instanceof AdmissionPolicy) {
                throw new InvalidArgumentException(sprintf(
                    'Rate limit policies must extend [%s].',
                    AdmissionPolicy::class,
                ));
            }

            if ($policy->afterCallback !== null || $policy->responseCallback !== null) {
                throw new InvalidArgumentException(
                    'Saloon rate limit policies may not define after or response callbacks.'
                );
            }
        }

        $limiter = $this->rateLimiterFor($resource);
        $limiterName = $this->limiterNameFor($resource);
        $cooldown = Cooldown::for($resource->resolveRateLimitCooldownKeyFor($pendingRequest));

        while (true) {
            if (($result = $limiter->inspect($cooldown, $limiterName))->denied()) {
                $this->waitForRateLimit($resource, $cooldown, $result);

                continue;
            }

            foreach ($limiter->consumeMany($policies, $limiterName) as $index => $result) {
                if ($result->denied()) {
                    $this->waitForRateLimit($resource, $policies[$index], $result);

                    // Another request may publish a cooldown while this one waits.
                    continue 2;
                }
            }

            return;
        }
    }

    /**
     * Record connector and request cooldowns from a transport response.
     */
    protected function recordRateLimitCooldowns(PendingRequest $pendingRequest, Response $response): void
    {
        $this->recordRateLimitCooldownFor($pendingRequest, $response, $pendingRequest->connector());
        $this->recordRateLimitCooldownFor($pendingRequest, $response, $pendingRequest->request());
    }

    /**
     * Record one resource's response-derived cooldown.
     */
    protected function recordRateLimitCooldownFor(
        PendingRequest $pendingRequest,
        Response $response,
        Connector|Request $resource,
    ): void {
        if (! $resource->usesRateLimits($pendingRequest)
            || ($seconds = $resource->resolveRateLimitCooldownFor($response)) === null) {
            return;
        }

        $this->rateLimiterFor($resource)->block(
            Cooldown::for($resource->resolveRateLimitCooldownKeyFor($pendingRequest)),
            $seconds,
            $this->limiterNameFor($resource),
        );
    }

    /**
     * Resolve the limiter name used for a resource's limits and cooldowns.
     */
    protected function limiterNameFor(Connector|Request $resource): string
    {
        return 'saloon:' . $resource->rateLimiterName();
    }

    /**
     * Resolve the framework limiter selected by a resource.
     */
    protected function rateLimiterFor(Connector|Request $resource): Limiter
    {
        return $this->rateLimiter->store(
            $resource->resolveRateLimitStoreName() ?? $this->config->nullableString('saloon.rate_limiter.store', null),
        );
    }

    /**
     * Wait for a denied policy or throw its result.
     */
    protected function waitForRateLimit(
        Connector|Request $resource,
        AdmissionPolicy|Cooldown $policy,
        Decision $result,
    ): void {
        if (! $resource->shouldWaitForRateLimits($policy, $result)) {
            throw new RateLimitReachedException($this->limiterNameFor($resource), $policy, $result);
        }

        ConnectionResolver::releaseIdleConnections();
        Sleep::sleep($result->retryAfter());
    }
}
