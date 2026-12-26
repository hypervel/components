<?php

declare(strict_types=1);

namespace Hypervel\OpenTelemetry\Instrumentation;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Response as HypervelResponse;
use Hypervel\HttpServer\Events\RequestCanceled;
use Hypervel\HttpServer\Events\RequestHandled;
use Hypervel\HttpServer\Events\RequestReceived;
use Hypervel\HttpServer\Events\ResponseSent;
use Hypervel\OpenTelemetry\Context\HeaderBagGetter;
use Hypervel\OpenTelemetry\Context\ResponseHeadersSetter;
use Hypervel\OpenTelemetry\Support\HttpTelemetryAttributes;
use Hypervel\OpenTelemetry\Support\LogContextScopeFactory;
use Hypervel\OpenTelemetry\Support\RequestTelemetryState;
use Hypervel\OpenTelemetry\Support\UserContextResolver;
use Hypervel\Routing\Route;
use OpenTelemetry\API\Common\Time\ClockInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Metrics\UpDownCounterInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\Propagation\NoopResponsePropagator;
use OpenTelemetry\Context\Propagation\ResponsePropagatorInterface;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use OpenTelemetry\SemConv\Attributes\ClientAttributes;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\NetworkAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use OpenTelemetry\SemConv\Attributes\UserAgentAttributes;
use OpenTelemetry\SemConv\Metrics\HttpMetrics;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function array_fill_keys;
use function array_map;
use function ltrim;
use function strlen;

class HttpServerInstrumentation extends AbstractInstrumentation
{
    protected const array DURATION_BOUNDARIES = [
        0.005,
        0.01,
        0.025,
        0.05,
        0.075,
        0.1,
        0.25,
        0.5,
        0.75,
        1,
        2.5,
        5,
        7.5,
        10,
    ];

    // Development-status conventions are defined here rather than imported, because
    // the sem-conv package removes renamed incubating constants in minor releases.
    protected const string ACTIVE_REQUESTS_METRIC = 'http.server.active_requests';

    /** @var array<string, true> */
    protected array $knownMethods = [];

    /** @var array<string, true> */
    protected array $excludedMethods = [];

    /** @var list<string> */
    protected array $excludedPaths = [];

    protected bool $userContext = false;

    protected bool $userContextOnly = false;

    protected ?TracerInterface $tracer = null;

    protected ?HistogramInterface $duration = null;

    protected ?UpDownCounterInterface $activeRequests = null;

    protected HttpTelemetryAttributes $httpAttributes;

    /**
     * Create HTTP server instrumentation.
     */
    public function __construct(
        protected Dispatcher $events,
        protected TracerProviderInterface $tracerProvider,
        protected MeterProviderInterface $meterProvider,
        protected TextMapPropagatorInterface $propagator,
        protected ResponsePropagatorInterface $responsePropagator,
        protected HeaderBagGetter $headerGetter,
        protected ResponseHeadersSetter $responseSetter,
        protected ClockInterface $clock,
        protected LogContextScopeFactory $logContextScopes,
        protected UserContextResolver $userContexts,
    ) {
    }

    /**
     * Register HTTP server listeners and instruments.
     */
    protected function registerInstrumentation(): void
    {
        /** @var list<string> $excludedMethods */
        $excludedMethods = $this->options->get('except_methods');
        /** @var list<string> $excludedPaths */
        $excludedPaths = $this->options->get('except_paths');

        $this->excludedMethods = array_fill_keys(array_map(strtoupper(...), $excludedMethods), true);
        $this->excludedPaths = $excludedPaths;
        $this->userContext = $this->options->enabled('user_context');
        $tracesEnabled = $this->tracesEnabled();
        $durationEnabled = $this->metricEnabled(HttpMetrics::HTTP_SERVER_REQUEST_DURATION);
        $activeRequestsEnabled = $this->metricEnabled(self::ACTIVE_REQUESTS_METRIC);
        $this->userContextOnly = ! $tracesEnabled
            && ! $durationEnabled
            && ! $activeRequestsEnabled
            && $this->userContext;

        if ($this->userContextOnly) {
            $this->events->listen(RequestReceived::class, function (RequestReceived $event): void {
                $this->requestReceived($event);
            });

            return;
        }

        /** @var list<string> $knownMethods */
        $knownMethods = $this->options->get('known_methods');
        /** @var list<string> $sensitiveQueryParameters */
        $sensitiveQueryParameters = $this->options->get('sensitive_query_parameters');
        /** @var list<string> $sensitiveHeaders */
        $sensitiveHeaders = $this->options->get('sensitive_headers');
        /** @var list<string> $requestHeaders */
        $requestHeaders = $this->options->get('request_headers');
        /** @var list<string> $responseHeaders */
        $responseHeaders = $this->options->get('response_headers');

        $this->knownMethods = array_fill_keys($knownMethods, true);
        $this->httpAttributes = new HttpTelemetryAttributes(
            $this->options->enabled('url_query'),
            $sensitiveQueryParameters,
            $sensitiveHeaders,
            $requestHeaders,
            $responseHeaders,
        );

        if ($tracesEnabled) {
            $this->tracer = $this->tracerProvider->getTracer('hypervel.http.server', schemaUrl: $this->schemaUrl());
        }

        $meter = $durationEnabled || $activeRequestsEnabled
            ? $this->meterProvider->getMeter('hypervel.http.server', schemaUrl: $this->schemaUrl())
            : null;

        if ($durationEnabled) {
            $this->duration = $meter->createHistogram(
                HttpMetrics::HTTP_SERVER_REQUEST_DURATION,
                's',
                'Duration of HTTP server requests.',
                ['ExplicitBucketBoundaries' => self::DURATION_BOUNDARIES],
            );
        }

        if ($activeRequestsEnabled) {
            $this->activeRequests = $meter->createUpDownCounter(
                self::ACTIVE_REQUESTS_METRIC,
                '{request}',
                'Number of active HTTP server requests.',
            );
        }

        $this->events->listen(RequestReceived::class, function (RequestReceived $event): void {
            $this->requestReceived($event);
        });
        $this->events->listen(ResponseSent::class, function (ResponseSent $event): void {
            $this->complete($event->request, $event->response, $event->exception);
        });
        $this->events->listen(RequestCanceled::class, function (RequestCanceled $event): void {
            // A sent response keeps its outcome; otherwise only a cleanup failure carrying the cancellation is one.
            $this->complete(
                $event->request,
                $event->response,
                $event->exception ?? ($event->response !== null || $this->isDirectCancellation($event->cancellation)
                    ? null
                    : $event->cancellation),
            );
        });

        if ($this->tracer !== null && ! $this->responsePropagator instanceof NoopResponsePropagator) {
            $this->events->listen(RequestHandled::class, function (RequestHandled $event): void {
                $this->requestHandled($event);
            });
        }
    }

    /**
     * Start telemetry for an accepted request.
     */
    protected function requestReceived(RequestReceived $event): void
    {
        $request = $event->request;

        if (($this->excludedMethods !== [] && isset($this->excludedMethods[$request->getRealMethod()]))
            || ($this->excludedPaths !== [] && $request->is(...$this->excludedPaths))
        ) {
            return;
        }

        if ($this->userContextOnly) {
            RequestTelemetryState::set(new RequestTelemetryState(
                $request,
                // Timing is unused here; keeping the field non-null avoids a check in metric modes.
                0,
                null,
                null,
                null,
                null,
                [],
                false,
            ));

            return;
        }

        $methodAttributes = $this->methodAttributes($request);
        $activeRequestAttributes = $this->activeRequestAttributes($request, $methodAttributes);
        $startedAt = $this->tracer === null && $this->duration === null
            ? 0
            : $this->clock->now();
        $span = null;
        $context = null;
        $scope = null;

        if ($this->tracer !== null) {
            $parent = $this->propagator->extract($request->headers, $this->headerGetter);
            $span = $this->tracer
                // @phpstan-ignore argument.type (an HTTP span name starts with the request method)
                ->spanBuilder($this->httpAttributes->spanName(
                    $methodAttributes[HttpAttributes::HTTP_REQUEST_METHOD],
                ))
                ->setSpanKind(SpanKind::KIND_SERVER)
                ->setParent($parent)
                ->setStartTimestamp($startedAt)
                ->setAttributes($activeRequestAttributes)
                ->startSpan();
            $context = $span->storeInContext($parent);
            $scope = $context->activate();
        }

        // The terminal event also runs when collecting request details fails.
        $state = new RequestTelemetryState(
            $request,
            $startedAt,
            $span,
            $context,
            $scope,
            null,
            $activeRequestAttributes,
            false,
        );
        RequestTelemetryState::set($state);

        if ($span !== null) {
            $state->logContextScope = $this->logContextScopes->activate($span->getContext());

            if ($span->isRecording()) {
                $span->setAttributes($this->requestTraceAttributes($request, $methodAttributes));
            }
        }

        if ($this->activeRequests !== null) {
            $this->activeRequests->add(1, $activeRequestAttributes, $context);
            $state->activeRequestRecorded = true;
        }
    }

    /**
     * Inject configured response propagation before transport send.
     */
    protected function requestHandled(RequestHandled $event): void
    {
        $state = RequestTelemetryState::current();

        if ($state === null
            || $state->completed
            || $state->request !== $event->request
            || $state->context === null
        ) {
            return;
        }

        $this->responsePropagator->inject($event->response, $this->responseSetter, $state->context);
    }

    /**
     * Complete telemetry at the response transport boundary, or where cancellation stopped the request.
     *
     * The response is null when none was sent; the exception is the lifecycle failure, if any.
     */
    protected function complete(Request $request, ?Response $response, ?Throwable $exception): void
    {
        $state = RequestTelemetryState::current();

        if ($state === null || $state->completed || $state->request !== $request) {
            return;
        }

        $state->completed = true;
        $recordingSpan = $state->span?->isRecording() ?? false;
        $finishedAt = $state->span === null && $this->duration === null
            ? 0
            : $this->clock->now();
        $errorType = null;
        $completionAttributes = [];

        try {
            if ($recordingSpan || $this->duration !== null) {
                $statusCode = $response?->getStatusCode();
                $exception ??= $this->responseException($response);
                $errorType = $exception !== null
                    ? $exception::class
                    : ($statusCode !== null && $statusCode >= 500 ? (string) $statusCode : null);
                $completionAttributes = $this->completionAttributes(
                    $state->request,
                    $state->activeRequestAttributes,
                    $statusCode,
                    $errorType,
                );
            }

            if ($recordingSpan) {
                // @phpstan-ignore argument.type (an HTTP span name starts with the request method)
                $state->span->updateName($this->httpAttributes->spanName(
                    $state->activeRequestAttributes[HttpAttributes::HTTP_REQUEST_METHOD],
                    // @phpstan-ignore argument.type (the route attribute is a string)
                    $completionAttributes[HttpAttributes::HTTP_ROUTE] ?? null,
                ));
                $state->span->setAttributes($completionAttributes);

                if ($response !== null) {
                    $state->span->setAttributes($this->responseTraceAttributes($response));
                }

                if ($errorType !== null) {
                    $state->span->setStatus(StatusCode::STATUS_ERROR);
                }
            }

            if ($this->duration !== null) {
                $this->duration->record(
                    ($finishedAt - $state->startedAt) / ClockInterface::NANOS_PER_SECOND,
                    $completionAttributes,
                    $state->context,
                );
            }

            // Resolved last: an application user resolver may fail or be canceled
            // and must not drop the outcome recorded above.
            if ($recordingSpan && $this->userContext) {
                // @phpstan-ignore argument.type (the application's resolver names the user attributes)
                $state->span->setAttributes($this->userContexts->resolve($state));
            }
        } finally {
            if ($state->activeRequestRecorded) {
                $this->activeRequests?->add(-1, $state->activeRequestAttributes, $state->context);
                $state->activeRequestRecorded = false;
            }

            $state->logContextScope?->close();
            $state->logContextScope = null;
            $state->scope?->detach();
            $state->scope = null;
            $state->span?->end($finishedAt);
        }
    }

    /**
     * Return normalized method attributes for a server request.
     *
     * @return array<non-empty-string, string>
     */
    protected function methodAttributes(Request $request): array
    {
        $method = $request->getRealMethod();
        $originalMethod = $request->server->get('REQUEST_METHOD', 'GET');
        $known = isset($this->knownMethods[$method]);
        $attributes = [
            HttpAttributes::HTTP_REQUEST_METHOD => $known
                ? $method
                : HttpAttributes::HTTP_REQUEST_METHOD_VALUE_OTHER,
        ];

        if (! $known || $originalMethod !== $method) {
            $attributes[HttpAttributes::HTTP_REQUEST_METHOD_ORIGINAL] = $originalMethod;
        }

        return $attributes;
    }

    /**
     * Return attributes available when request processing starts.
     *
     * @param array<non-empty-string, string> $methodAttributes
     * @return array<non-empty-string, string>
     */
    protected function activeRequestAttributes(Request $request, array $methodAttributes): array
    {
        return [
            HttpAttributes::HTTP_REQUEST_METHOD => $methodAttributes[HttpAttributes::HTTP_REQUEST_METHOD],
            UrlAttributes::URL_SCHEME => $request->getScheme(),
        ];
    }

    /**
     * Return recording-only request attributes.
     *
     * @param array<non-empty-string, string> $methodAttributes
     * @return array<non-empty-string, array<string>|int|string>
     */
    protected function requestTraceAttributes(Request $request, array $methodAttributes): array
    {
        $attributes = $methodAttributes;
        $attributes[UrlAttributes::URL_PATH] = $request->getPathInfo();

        if ($this->options->enabled('url_query')) {
            $query = $this->httpAttributes->query($request->getQueryString());

            if ($query !== null) {
                $attributes[UrlAttributes::URL_QUERY] = $query;
            }
        }

        if (($version = $this->httpAttributes->protocolVersion($request->getProtocolVersion())) !== null) {
            $attributes[NetworkAttributes::NETWORK_PROTOCOL_VERSION] = $version;
        }

        if (($address = $request->getClientIp()) !== null) {
            $attributes[ClientAttributes::CLIENT_ADDRESS] = $address;
        }

        if (($userAgent = $request->headers->get('User-Agent')) !== null) {
            $attributes[UserAgentAttributes::USER_AGENT_ORIGINAL] = $userAgent;
        }

        $contentLength = $this->httpAttributes->contentLength($request->headers->get('Content-Length'));

        if ($contentLength !== null) {
            $attributes[HttpTelemetryAttributes::REQUEST_BODY_SIZE] = $contentLength;
        }

        if ($this->options->get('request_headers') !== []) {
            // @phpstan-ignore argument.type (a received header has a string value)
            $attributes += $this->httpAttributes->requestHeaderAttributes($request->headers->all());
        }

        return $attributes;
    }

    /**
     * Return attributes available when request processing completes.
     *
     * @param array<non-empty-string, string> $startAttributes
     * @return array<non-empty-string, int|string>
     */
    protected function completionAttributes(
        Request $request,
        array $startAttributes,
        ?int $statusCode,
        ?string $errorType,
    ): array {
        $route = $request->route();
        $attributes = $startAttributes;

        if ($route instanceof Route) {
            $attributes[HttpAttributes::HTTP_ROUTE] = '/' . ltrim($route->uri(), '/');
        }

        if ($statusCode !== null) {
            $attributes[HttpAttributes::HTTP_RESPONSE_STATUS_CODE] = $statusCode;
        }

        if (($version = $this->httpAttributes->protocolVersion($request->getProtocolVersion())) !== null) {
            $attributes[NetworkAttributes::NETWORK_PROTOCOL_VERSION] = $version;
        }

        if ($errorType !== null) {
            $attributes[ErrorAttributes::ERROR_TYPE] = $errorType;
        }

        return $attributes;
    }

    /**
     * Return recording-only response attributes.
     *
     * @return array<non-empty-string, array<string>|int>
     */
    protected function responseTraceAttributes(Response $response): array
    {
        $contentLength = $this->httpAttributes->contentLength($response->headers->get('Content-Length'));

        if ($contentLength === null && ($content = $response->getContent()) !== false) {
            $contentLength = strlen($content);
        }

        $attributes = $contentLength === null ? [] : [HttpTelemetryAttributes::RESPONSE_BODY_SIZE => $contentLength];

        if ($this->options->get('response_headers') !== []) {
            // @phpstan-ignore argument.type (an allowlisted response header has string values)
            $attributes += $this->httpAttributes->responseHeaderAttributes($response->headers->all());
        }

        return $attributes;
    }

    /**
     * Return the application exception retained by a Hypervel response.
     */
    protected function responseException(?Response $response): ?Throwable
    {
        return match (true) {
            $response instanceof HypervelResponse,
            $response instanceof JsonResponse,
            $response instanceof RedirectResponse => $response->exception,
            default => null,
        };
    }
}
