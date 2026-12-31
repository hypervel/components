<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Features;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\TransferStats;
use GuzzleHttp\Utils;
use Hypervel\Contracts\Container\Container;
use Hypervel\Http\Client\PendingRequest;
use Hypervel\Sentry\Features\Concerns\ResolvesEventOrigin;
use Hypervel\Sentry\Http\HttpData;
use Hypervel\Sentry\Integration;
use Hypervel\Support\Attributes\BootOnly;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use SensitiveParameter;
use Sentry\Breadcrumb;
use Sentry\DataCollection\DataCollectionPolicy;
use Sentry\DataCollection\HttpMessageType;
use Sentry\DataCollection\HttpUrlCollector;
use Sentry\SentrySdk;
use Sentry\State\HubInterface;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanStatus;
use Throwable;

use function debug_backtrace;
use function explode;
use function implode;
use function in_array;
use function microtime;
use function Sentry\getBaggage;
use function Sentry\getTraceparent;
use function str_contains;
use function str_starts_with;
use function trim;

/**
 * Instrument the requests of every Guzzle client: the HTTP client, directly constructed
 * clients and third-party SDKs built on Guzzle.
 *
 * A client or a single request opts out with the `sentry_enabled` option set to false.
 */
class HttpClientIntegration extends Feature
{
    use ResolvesEventOrigin;

    private const string FEATURE_KEY = 'http_client_requests';

    private const string MIDDLEWARE_NAME = 'sentry';

    private bool $tracingEnabled;

    private bool $breadcrumbsEnabled;

    private bool $traceOrigin;

    private int $traceOriginThresholdMs;

    public function __construct(Container $container, private readonly HttpData $httpData)
    {
        parent::__construct($container);
    }

    /**
     * Indicate if the feature is applicable to the current environment.
     */
    public function isApplicable(): bool
    {
        // An active SDK still propagates trace headers when local recording is disabled.
        return true;
    }

    /**
     * Instrument outgoing Guzzle requests.
     *
     * The middleware persists for the worker lifetime and affects every Guzzle client.
     */
    #[BootOnly]
    public function onBoot(): void
    {
        $userConfig = $this->getUserConfig();

        $this->tracingEnabled = $this->isTracingFeatureEnabled(self::FEATURE_KEY);
        $this->breadcrumbsEnabled = $this->isBreadcrumbFeatureEnabled(self::FEATURE_KEY);
        $this->traceOrigin = $userConfig['tracing']['http_client_requests_origin'] === true;
        $this->traceOriginThresholdMs = $userConfig['tracing']['http_client_requests_origin_threshold_ms'];

        Client::pushGlobalMiddleware($this->instrumentRequests(...), self::MIDDLEWARE_NAME);
    }

    /**
     * Trace each request and record its completed transfer.
     */
    protected function instrumentRequests(callable $handler): callable
    {
        return function (RequestInterface $request, #[SensitiveParameter] array $options) use ($handler): PromiseInterface {
            if (($options['sentry_enabled'] ?? true) === false) {
                return $handler($request, $options);
            }

            $hub = SentrySdk::getCurrentHub();
            $span = null;
            if ($this->tracingEnabled) {
                $parentSpan = $hub->getSpan();

                if ($parentSpan !== null && $parentSpan->getSampled()) {
                    $span = $parentSpan->startChild(
                        SpanContext::make()
                            ->setOp('http.client')
                            ->setOrigin('auto.http.guzzle')
                            ->setDescription($request->getMethod() . ' ' . self::buildPartialUri($request->getUri()))
                    );
                }
            }

            $stats = null;
            $backtrace = null;
            try {
                self::configurePropagation($options, $hub, $span);
                if ($span === null && ! $this->breadcrumbsEnabled) {
                    return $handler($request, $options);
                }

                // Guzzle calls on_stats once per hop. Record the last prepared request when the transfer settles.
                $callerOnStats = $options['on_stats'] ?? null;
                $options['on_stats'] = static function (TransferStats $transferStats) use (&$stats, $callerOnStats): void {
                    $stats = $transferStats;

                    if ($callerOnStats !== null) {
                        $callerOnStats($transferStats);
                    }
                };

                // An async request can settle after its caller has returned. SDKs such as AWS
                // also send synchronous calls this way, below their own middleware.
                if ($span !== null && $this->traceOrigin && ($options['synchronous'] ?? false) !== true) {
                    $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 64);
                }

                $promise = $handler($request, $options);
            } catch (Throwable $exception) {
                if ($span !== null || $this->breadcrumbsEnabled) {
                    $this->recordTransfer($span, $request, $stats, self::responseFromFailure($exception), $backtrace);
                }

                throw $exception;
            }

            return $promise->then(
                function (ResponseInterface $response) use ($span, $request, &$stats, $backtrace): ResponseInterface {
                    $this->recordTransfer($span, $request, $stats, $response, $backtrace);

                    return $response;
                },
                function (mixed $reason) use ($span, $request, &$stats, $backtrace): PromiseInterface {
                    $this->recordTransfer($span, $request, $stats, self::responseFromFailure($reason), $backtrace);

                    return Create::rejectionFor($reason);
                }
            );
        };
    }

    /**
     * Exclude partial responses whose status would mask a failed transfer.
     */
    private static function responseFromFailure(mixed $reason): ?ResponseInterface
    {
        return $reason instanceof ResponseException && ! $reason instanceof ResponseTransferException
            ? $reason->getResponse()
            : null;
    }

    /**
     * Finish the span and record the breadcrumb of a settled transfer.
     *
     * The last transfer stats hold the prepared request of the final redirect, including the
     * request options and middleware changes; the entry request is used when there are none.
     *
     * @param null|list<array{file?: string, line?: int, ...}> $backtrace
     */
    private function recordTransfer(?Span $span, RequestInterface $request, ?TransferStats $stats, ?ResponseInterface $response, ?array $backtrace): void
    {
        $request = $stats?->getRequest() ?? $request;
        $uri = $request->getUri();
        if (str_contains($uri->getFragment(), '=')) {
            $uri = $uri->withFragment('');
        }
        $policy = DataCollectionPolicy::fromHub(SentrySdk::getCurrentHub());
        if ($uri->getQuery() !== '' && $policy->getDataCollection()?->getUrlQueryParams()->isOff() === false) {
            $uri = $uri->withQuery($this->httpData->redactor->query($uri->getQuery()));
        }
        $data = [
            'url' => self::buildPartialUri($uri),
            'http.fragment' => $uri->getFragment(),
            'http.request.method' => $request->getMethod(),
            'http.request.body.size' => $request->getBody()->getSize(),
            ...self::collectUrlData($policy, $uri),
        ];
        $responseData = $response === null ? [] : [
            'http.response.status_code' => $response->getStatusCode(),
            'http.response.body.size' => $response->getBody()->getSize(),
        ];

        if ($span !== null) {
            $span->setDescription($request->getMethod() . ' ' . $data['url']);
            $span->setData([
                ...$data,
                ...$this->httpData->clientSpan($policy, HttpMessageType::outgoingRequest(), $request),
                ...$responseData,
            ]);

            if ($response === null) {
                $span->setStatus(SpanStatus::internalError());
            } else {
                $span->setData($this->httpData->clientSpan($policy, HttpMessageType::incomingResponse(), $response));
                $span->setHttpStatus($response->getStatusCode());
            }

            if ($this->traceOrigin && (microtime(true) - $span->getStartTimestamp()) * 1000 >= $this->traceOriginThresholdMs) {
                // Synchronous completion sits below the promise queue and middleware, so look deeper than other origins.
                $origin = $this->resolveEventOrigin($backtrace ?? debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40));

                if ($origin !== null) {
                    $span->setData($origin);
                }
            }

            $span->finish();
        }

        if ($this->breadcrumbsEnabled) {
            $statusCode = $response?->getStatusCode();
            $breadcrumbData = [...$data, ...$responseData];

            if ($stats?->getTransferTime() !== null) {
                $breadcrumbData['duration'] = $stats->getTransferTime() * 1000;
            }

            Integration::addBreadcrumb(new Breadcrumb(
                match (true) {
                    $statusCode === null, $statusCode >= 500 => Breadcrumb::LEVEL_ERROR,
                    $statusCode >= 400 => Breadcrumb::LEVEL_WARNING,
                    default => Breadcrumb::LEVEL_INFO,
                },
                Breadcrumb::TYPE_HTTP,
                'http',
                null,
                $breadcrumbData
            ));
        }
    }

    /**
     * Collect the query string and full URL of an outgoing request.
     *
     * @return array<string, string>
     */
    private static function collectUrlData(DataCollectionPolicy $policy, UriInterface $uri): array
    {
        if ($policy->getDataCollection() === null) {
            return [];
        }

        $data = [];

        $queryString = HttpUrlCollector::collectQueryString($policy, $uri->getQuery());
        if ($queryString !== null) {
            $data['http.query'] = $queryString;
        }

        $fullUrl = HttpUrlCollector::collect($policy, HttpMessageType::outgoingRequest(), $uri);
        if ($fullUrl !== null) {
            $data['url.full'] = $fullUrl;
        }

        return $data;
    }

    /**
     * Apply the originating span's headers to each eligible destination.
     *
     * @param array<string, mixed> $options
     */
    private static function configurePropagation(#[SensitiveParameter] array &$options, HubInterface $hub, ?Span $span): void
    {
        if (($options[PendingRequest::TRACE_PROPAGATION_OPTION] ?? true) === false) {
            return;
        }

        $client = $hub->getClient();
        if ($client === null) {
            return;
        }

        $targets = $client->getOptions()->getTracePropagationTargets();
        if ($targets === []) {
            return;
        }

        // A pending HTTP span must never become the parent of another concurrent request.
        $traceparent = $span?->toTraceparent() ?? getTraceparent($hub);
        $baggage = $span?->toBaggage() ?? getBaggage($hub);
        if ($traceparent === '' && $baggage === '') {
            return;
        }

        $mapper = $options['map_request'] ?? null;
        $trackChanges = $targets !== null || $mapper !== null;
        $initial = $previous = [];
        $options['map_request'] = static function (RequestInterface $request) use ($targets, $traceparent, $baggage, $mapper, $trackChanges, &$initial, &$previous): RequestInterface {
            // Redirects inherit the previous hop's headers. An outer retry can replay the
            // initial request instead, even after a redirect changed its baggage.
            foreach ($previous as $name => [$before, $after]) {
                $values = $request->getHeader($name);
                if ($values !== $after) {
                    if ($values !== $initial[$name][1]) {
                        continue;
                    }

                    $before = $initial[$name][0];
                }

                $request = $before === [] ? $request->withoutHeader($name) : $request->withHeader($name, $before);
            }

            if ($mapper !== null) {
                $request = Utils::mapRequest($request, $mapper);
            }

            if ($targets !== null && ! in_array($request->getUri()->getHost(), $targets, true)) {
                return $request;
            }

            if ($traceparent !== '') {
                if ($trackChanges) {
                    $previous['sentry-trace'] = [$request->getHeader('sentry-trace'), [$traceparent]];
                }
                $request = $request->withHeader('sentry-trace', $traceparent);
            }

            if ($baggage !== '') {
                $value = $request->hasHeader('baggage') ? self::mergeBaggage($request->getHeaderLine('baggage'), $baggage) : $baggage;
                if ($trackChanges) {
                    $previous['baggage'] = [$request->getHeader('baggage'), [$value]];
                }
                $request = $request->withHeader('baggage', $value);
            }

            if ($trackChanges && $initial === []) {
                $initial = $previous;
            }

            return $request;
        };
    }

    /**
     * Replace Sentry's sampling context without discarding other vendors' members.
     */
    private static function mergeBaggage(string $existing, string $baggage): string
    {
        $members = [];
        foreach (explode(',', $existing) as $member) {
            $member = trim($member);
            if ($member !== '' && ! str_starts_with($member, 'sentry-')) {
                $members[] = $member;
            }
        }

        $members[] = $baggage;

        return implode(',', $members);
    }

    /**
     * Build a partial URI string excluding query and fragment.
     */
    private static function buildPartialUri(UriInterface $uri): string
    {
        $result = $uri->getScheme() . '://' . $uri->getHost();

        $port = $uri->getPort();
        if ($port !== null) {
            $result .= ':' . $port;
        }

        return $result . $uri->getPath();
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        Client::removeGlobalMiddleware(self::MIDDLEWARE_NAME);
    }
}
