<?php

declare(strict_types=1);

namespace Hypervel\OpenTelemetry\Instrumentation;

use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Http\Client\Factory;
use Hypervel\Http\Client\PendingRequest;
use Hypervel\OpenTelemetry\Context\PsrRequestHeadersSetter;
use Hypervel\OpenTelemetry\OpenTelemetryManager;
use Hypervel\OpenTelemetry\Support\ExceptionContextRegistry;
use Hypervel\OpenTelemetry\Support\HttpTelemetryAttributes;
use Hypervel\OpenTelemetry\Support\OperationOrigin;
use Hypervel\OpenTelemetry\Support\ProcessIdentity;
use OpenTelemetry\API\Behavior\LogsMessagesTrait;
use OpenTelemetry\API\Common\Time\ClockInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\NetworkAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use OpenTelemetry\SemConv\Metrics\HttpMetrics;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use SensitiveParameter;
use Throwable;
use UnexpectedValueException;

use function array_fill_keys;
use function array_replace;
use function is_string;
use function strtolower;

class HttpClientInstrumentation extends AbstractInstrumentation
{
    use LogsMessagesTrait;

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

    protected const string REDIRECT_COUNT_OPTION = '__redirect_count';

    // Development-status conventions are defined here rather than imported, because
    // the sem-conv package removes renamed incubating constants in minor releases.
    protected const string URL_TEMPLATE = 'url.template';

    /** @var array<string, true> */
    protected array $knownMethods = [];

    protected bool $manual = false;

    protected ?TracerInterface $tracer = null;

    protected ?HistogramInterface $duration = null;

    protected HttpTelemetryAttributes $httpAttributes;

    /**
     * Create HTTP client instrumentation.
     */
    public function __construct(
        protected Factory $factory,
        protected TracerProviderInterface $tracerProvider,
        protected MeterProviderInterface $meterProvider,
        protected TextMapPropagatorInterface $propagator,
        protected PsrRequestHeadersSetter $requestSetter,
        protected ClockInterface $clock,
        protected OpenTelemetryManager $manager,
        protected ExceptionContextRegistry $exceptionContexts,
        protected OperationOrigin $origins,
        protected ProcessIdentity $identity,
    ) {
    }

    /**
     * Register HTTP client middleware and instruments.
     */
    protected function registerInstrumentation(): void
    {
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
        $this->manual = $this->options->enabled('manual');
        $this->httpAttributes = new HttpTelemetryAttributes(
            $this->options->enabled('url_query'),
            $sensitiveQueryParameters,
            $sensitiveHeaders,
            $requestHeaders,
            $responseHeaders,
        );

        if ($this->tracesEnabled()) {
            $this->tracer = $this->tracerProvider->getTracer('hypervel.http.client', schemaUrl: $this->schemaUrl());
        }

        if ($this->metricEnabled(HttpMetrics::HTTP_CLIENT_REQUEST_DURATION)) {
            $this->duration = $this->meterProvider
                ->getMeter('hypervel.http.client', schemaUrl: $this->schemaUrl())
                ->createHistogram(
                    HttpMetrics::HTTP_CLIENT_REQUEST_DURATION,
                    's',
                    'Duration of HTTP client requests.',
                    ['ExplicitBucketBoundaries' => self::DURATION_BOUNDARIES],
                );
        }

        $this->factory->globalMiddleware($this->middleware());
    }

    /**
     * Return the physical-send middleware.
     */
    protected function middleware(): Closure
    {
        return function (callable $handler): Closure {
            return function (RequestInterface $request, #[SensitiveParameter] array $options) use ($handler): PromiseInterface {
                $trace = $this->tracer !== null && $this->shouldTrace($options);

                if (! $trace && $this->duration === null) {
                    return $handler($request, $options);
                }

                $methodAttributes = $this->methodAttributes($request);
                $requestAttributes = $this->requestAttributes($request, $methodAttributes);
                $startedAt = $this->clock->now();
                $parent = Context::getCurrent();
                $context = $parent;
                $span = null;

                try {
                    if ($trace) {
                        $span = $this->tracer
                            // @phpstan-ignore argument.type (an HTTP span name starts with the request method)
                            ->spanBuilder($this->httpAttributes->spanName(
                                $methodAttributes[HttpAttributes::HTTP_REQUEST_METHOD],
                            ))
                            ->setSpanKind(SpanKind::KIND_CLIENT)
                            ->setParent($parent)
                            ->setStartTimestamp($startedAt)
                            ->setAttributes($requestAttributes)
                            ->startSpan();
                        $context = $span->storeInContext($parent);

                        if (($options[PendingRequest::TRACE_PROPAGATION_OPTION] ?? true) !== false) {
                            $this->propagator->inject($request, $this->requestSetter, $context);
                        }

                        if ($span->isRecording()) {
                            $span->setAttributes($this->requestTraceAttributes(
                                $request,
                                $methodAttributes,
                                $options,
                            ));
                            $this->applyUrlTemplate($span, $request, $methodAttributes);
                        }
                    }

                    $promise = $handler($request, $options);
                } catch (Throwable $exception) {
                    $this->completeFailure(
                        $exception,
                        $span,
                        $context,
                        $startedAt,
                        $requestAttributes,
                    );

                    throw $exception;
                }

                return $promise->then(
                    function (ResponseInterface $response) use (
                        $span,
                        $context,
                        $startedAt,
                        $requestAttributes,
                    ): ResponseInterface {
                        $this->completeResponse(
                            $response,
                            $span,
                            $context,
                            $startedAt,
                            $requestAttributes,
                        );

                        return $response;
                    },
                    function (mixed $reason) use (
                        $span,
                        $context,
                        $startedAt,
                        $requestAttributes,
                    ): PromiseInterface {
                        if ($reason instanceof Throwable) {
                            $this->completeFailure(
                                $reason,
                                $span,
                                $context,
                                $startedAt,
                                $requestAttributes,
                            );
                        } else {
                            if ($span?->isRecording()) {
                                $span->setAttribute(
                                    ErrorAttributes::ERROR_TYPE,
                                    ErrorAttributes::ERROR_TYPE_VALUE_OTHER,
                                );
                                $span->setStatus(StatusCode::STATUS_ERROR);
                            }

                            $this->complete(
                                $span,
                                $context,
                                $startedAt,
                                array_replace($requestAttributes, [
                                    ErrorAttributes::ERROR_TYPE => ErrorAttributes::ERROR_TYPE_VALUE_OTHER,
                                ]),
                            );
                        }

                        return Create::rejectionFor($reason);
                    },
                );
            };
        };
    }

    /**
     * Determine whether this request should create a client span.
     *
     * @param array<string, mixed> $options
     */
    protected function shouldTrace(#[SensitiveParameter] array $options): bool
    {
        return ($options[PendingRequest::TRACE_OPTION] ?? ! $this->manual) === true;
    }

    /**
     * Return the method attributes for a physical request.
     *
     * @return array<non-empty-string, string>
     */
    protected function methodAttributes(RequestInterface $request): array
    {
        $method = $request->getMethod();
        $known = isset($this->knownMethods[$method]);
        $attributes = [
            HttpAttributes::HTTP_REQUEST_METHOD => $known
                ? $method
                : HttpAttributes::HTTP_REQUEST_METHOD_VALUE_OTHER,
        ];

        if (! $known) {
            $attributes[HttpAttributes::HTTP_REQUEST_METHOD_ORIGINAL] = $method;
        }

        return $attributes;
    }

    /**
     * Return attributes shared by the span and duration metric.
     *
     * @param array<non-empty-string, string> $methodAttributes
     * @return array<non-empty-string, int|string>
     */
    protected function requestAttributes(RequestInterface $request, array $methodAttributes): array
    {
        $uri = $request->getUri();

        $attributes = [
            HttpAttributes::HTTP_REQUEST_METHOD => $methodAttributes[HttpAttributes::HTTP_REQUEST_METHOD],
            ServerAttributes::SERVER_ADDRESS => $uri->getHost(),
        ];

        if (($port = $this->effectivePort($uri)) !== null) {
            $attributes[ServerAttributes::SERVER_PORT] = $port;
        }

        return $attributes;
    }

    /**
     * Return recording-only request attributes.
     *
     * @param array<non-empty-string, string> $methodAttributes
     * @param array<string, mixed> $options
     * @return array<non-empty-string, array<string>|int|string>
     */
    protected function requestTraceAttributes(
        RequestInterface $request,
        array $methodAttributes,
        array $options,
    ): array {
        $uri = $request->getUri();
        $resendCount = ($options[PendingRequest::PRIOR_SENDS_OPTION] ?? 0)
            + ($options[self::REDIRECT_COUNT_OPTION] ?? 0);

        $attributes = $methodAttributes;
        $attributes[UrlAttributes::URL_FULL] = $this->httpAttributes->fullUrl($uri);
        $attributes[UrlAttributes::URL_SCHEME] = $uri->getScheme();

        if ($resendCount > 0) {
            $attributes[HttpAttributes::HTTP_REQUEST_RESEND_COUNT] = $resendCount;
        }

        $contentLength = $this->httpAttributes->contentLength($request->getHeaderLine('Content-Length'));

        if ($contentLength !== null) {
            $attributes[HttpTelemetryAttributes::REQUEST_BODY_SIZE] = $contentLength;
        }

        if ($this->options->get('request_headers') !== []) {
            $attributes += $this->httpAttributes->requestHeaderAttributes($request->getHeaders());
        }

        // @phpstan-ignore return.type (the HTTP client and Guzzle's redirect middleware store both counters as integers)
        return $attributes;
    }

    /**
     * Apply an application-provided URL template to a recording span.
     *
     * @param array<non-empty-string, string> $methodAttributes
     */
    protected function applyUrlTemplate(
        SpanInterface $span,
        RequestInterface $request,
        array $methodAttributes,
    ): void {
        $resolver = $this->manager->urlTemplateResolver();

        if ($resolver === null) {
            return;
        }

        try {
            $template = $resolver($request);

            if ($template !== null && ! is_string($template)) {
                throw new UnexpectedValueException(
                    'The OpenTelemetry URL-template resolver must return a string or null.',
                );
            }
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            self::logError('OpenTelemetry URL-template resolution failed.', ['exception' => $exception]);

            return;
        }

        if ($template !== null) {
            $span->setAttribute(self::URL_TEMPLATE, $template);
            $span->updateName($this->httpAttributes->spanName(
                $methodAttributes[HttpAttributes::HTTP_REQUEST_METHOD],
                $template,
            ));
        }
    }

    /**
     * Complete a successful physical request.
     *
     * @param array<non-empty-string, int|string> $requestAttributes
     */
    protected function completeResponse(
        ResponseInterface $response,
        ?SpanInterface $span,
        ContextInterface $context,
        int $startedAt,
        array $requestAttributes,
    ): void {
        $statusCode = $response->getStatusCode();
        $errorType = $statusCode >= 400 ? (string) $statusCode : null;
        $attributes = $requestAttributes;
        $attributes[HttpAttributes::HTTP_RESPONSE_STATUS_CODE] = $statusCode;
        $attributes[NetworkAttributes::NETWORK_PROTOCOL_VERSION] = $response->getProtocolVersion();

        if ($errorType !== null) {
            $attributes[ErrorAttributes::ERROR_TYPE] = $errorType;
        }

        if ($span?->isRecording()) {
            $traceAttributes = $attributes;
            $contentLength = $this->httpAttributes->contentLength($response->getHeaderLine('Content-Length'));

            if ($contentLength !== null) {
                $traceAttributes[HttpTelemetryAttributes::RESPONSE_BODY_SIZE] = $contentLength;
            }

            if ($this->options->get('response_headers') !== []) {
                $traceAttributes += $this->httpAttributes->responseHeaderAttributes($response->getHeaders());
            }

            $span->setAttributes($traceAttributes);

            if ($errorType !== null) {
                $span->setStatus(StatusCode::STATUS_ERROR);
            }
        }

        $this->complete($span, $context, $startedAt, $attributes);
    }

    /**
     * Complete a failed or canceled physical request.
     *
     * @param array<non-empty-string, int|string> $requestAttributes
     */
    protected function completeFailure(
        Throwable $exception,
        ?SpanInterface $span,
        ContextInterface $context,
        int $startedAt,
        array $requestAttributes,
    ): void {
        // HTTP client semantic conventions leave a canceled request's status unset and omit error.type.
        if ($this->isDirectCancellation($exception)) {
            $this->complete($span, $context, $startedAt, $requestAttributes);

            return;
        }

        if ($span !== null) {
            $this->exceptionContexts->associate(
                $exception,
                $context,
                $this->origins->resolve($context, $this->identity),
            );

            if ($span->isRecording()) {
                $span->recordException($exception);
                $span->setAttribute(ErrorAttributes::ERROR_TYPE, $exception::class);
                $span->setStatus(StatusCode::STATUS_ERROR);
            }
        }

        $this->complete(
            $span,
            $context,
            $startedAt,
            array_replace($requestAttributes, [ErrorAttributes::ERROR_TYPE => $exception::class]),
        );
    }

    /**
     * Record the duration and end the client span.
     *
     * @param array<non-empty-string, int|string> $attributes
     */
    protected function complete(
        ?SpanInterface $span,
        ContextInterface $context,
        int $startedAt,
        array $attributes,
    ): void {
        $finishedAt = $this->clock->now();

        $this->duration?->record(
            ($finishedAt - $startedAt) / ClockInterface::NANOS_PER_SECOND,
            $attributes,
            $context,
        );
        $span?->end($finishedAt);
    }

    /**
     * Return the effective HTTP port.
     */
    protected function effectivePort(UriInterface $uri): ?int
    {
        if (($port = $uri->getPort()) !== null) {
            return $port;
        }

        return match (strtolower($uri->getScheme())) {
            'http' => 80,
            'https' => 443,
            default => null,
        };
    }
}
