<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Tracing;

use Closure;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Http\Request;
use Hypervel\HttpServer\Events\RequestCanceled;
use Hypervel\Sentry\Features\Concerns\WorksWithSpans;
use Hypervel\Sentry\Http\HttpData;
use Hypervel\Sentry\Http\HypervelRequestFetcher;
use Sentry\DataCollection\DataCollectionPolicy;
use Sentry\DataCollection\HttpBodyCollector;
use Sentry\DataCollection\HttpMessageType;
use Sentry\DataCollection\HttpSpanDataCollector;
use Sentry\Profiling\Profiles;
use Sentry\SentrySdk;
use Sentry\State\HubInterface;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionSource;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function ltrim;
use function Sentry\continueTrace;
use function sprintf;
use function strtoupper;

/**
 * @internal
 */
class Middleware
{
    use WorksWithSpans;

    /**
     * The current active transaction.
     */
    protected ?Transaction $transaction = null;

    /**
     * The span for the `app.handle` part of the application.
     */
    protected ?Span $appSpan = null;

    /**
     * Whether a defined route was matched in the application.
     */
    private bool $didRouteMatch = false;

    /**
     * Create a new tracing middleware instance.
     */
    public function __construct(
        private readonly HttpData $httpData,
        private readonly bool $continueAfterResponse = true,
        private readonly bool $traceMissingRoutes = false,
    ) {
    }

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->bound(HubInterface::class)) {
            $this->startTransaction($request);
        }

        return $next($request);
    }

    /**
     * Perform cleanup after the response has been sent.
     *
     * When after-response tracing is enabled, a Coroutine::defer() registered
     * in startTransaction() finishes the transaction after deferred work.
     */
    public function terminate(Request $request, Response $response): void
    {
        // If there is no transaction there is nothing for us to do
        if ($this->transaction === null) {
            return;
        }

        if ($this->shouldRouteBeIgnored()) {
            $this->discardTransaction($this->transaction);

            return;
        }

        if ($this->appSpan !== null) {
            $this->appSpan->finish();
            $this->appSpan = null;
        }

        $this->transaction->setData($this->collectRequestData());

        $this->hydrateResponseData($this->transaction, $response);

        if (! $this->continueAfterResponse) {
            $this->finishTransaction();
        }
    }

    /**
     * Complete the transaction when cancellation stopped the request before it terminated.
     */
    public function requestCanceled(RequestCanceled $event): void
    {
        if ($this->transaction === null) {
            return;
        }

        if ($this->shouldRouteBeIgnored()) {
            $this->discardTransaction($this->transaction);

            return;
        }

        if ($this->appSpan !== null) {
            $this->appSpan->finish();
            $this->appSpan = null;
        }

        $this->transaction->setData($this->collectRequestData());

        if ($event->response !== null) {
            $this->hydrateResponseData($this->transaction, $event->response);
        } elseif (($status = $this->cancellationStatus($event->cancellation, $event->exception)) !== null) {
            $this->transaction->setStatus($status);
        }

        if (! $this->continueAfterResponse) {
            $this->finishTransaction();
        }
    }

    /**
     * Start the transaction for the incoming request.
     */
    private function startTransaction(Request $request): void
    {
        $hub = SentrySdk::getCurrentHub();
        $client = $hub->getClient();

        // Prevent starting a new transaction if we are already in a transaction
        if ($hub->getTransaction() !== null) {
            return;
        }

        $context = continueTrace(
            // @phpstan-ignore argument.type (`HeaderBag::get()` with a string default returns null only for a header set to null)
            $request->header('sentry-trace', ''),
            // @phpstan-ignore argument.type (`HeaderBag::get()` with a string default returns null only for a header set to null)
            $request->header('baggage', '')
        );

        // OTLP external propagation relies on the scope not already carrying a Sentry span,
        // but continueTrace() still needs to run so incoming distributed trace headers can
        // populate the scope propagation context while tracing is disabled.
        if ($client === null || ! $client->getOptions()->isTracingEnabled()) {
            return;
        }

        $requestPath = '/' . ltrim($request->path(), '/');

        $context->setOp('http.server');
        $context->setName($requestPath);
        $context->setOrigin('auto.http.server');
        $context->setSource(TransactionSource::url());
        $context->setStartTimestamp($request->startedAtTimestamp());

        $context->setData([
            'url' => $requestPath,
            'http.request.method' => strtoupper($request->method()),
        ]);

        $transaction = $hub->startTransaction($context);

        $hub->setSpan($transaction);

        // If this transaction is not sampled, we can stop here to prevent doing work for nothing
        if (! $transaction->getSampled()) {
            return;
        }

        $this->transaction = $transaction;

        if ($this->continueAfterResponse) {
            // The application outlives the request, so finish the transaction in the request coroutine.
            // This runs before the outer runtime context ends and after later after-response work because
            // coroutine defers are LIFO.
            Coroutine::defer(function (): void {
                $this->finishTransaction();
            });
        }

        $this->appSpan = $transaction->startChild(
            SpanContext::make()
                ->setOp('middleware.handle')
                ->setOrigin('auto.http.server')
        );

        $hub->setSpan($this->appSpan);
    }

    /**
     * Discard the current transaction.
     */
    private function discardTransaction(Transaction $transaction): void
    {
        $this->appSpan = null;
        $this->transaction = null;
        $this->didRouteMatch = false;

        $hub = SentrySdk::getCurrentHub();
        $hub->setSpan(null);

        // A discarded transaction never reaches the SDK's finish() cleanup.
        Profiles::getInstance()->continuousProfiler()->stopForRootSpan((string) $transaction->getSpanId());

        try {
            $transaction->getProfiler()?->stop();
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            $hub->getClient()?->getOptions()->getLoggerOrNullLogger()->error(sprintf('Failed to stop the profiler. Reason: "%s".', $exception->getMessage()), ['exception' => $exception]);
        } finally {
            $transaction->detachProfiler();
        }
    }

    /**
     * Collect the request data for the transaction.
     *
     * @return array<string, mixed>
     */
    private function collectRequestData(): array
    {
        $policy = DataCollectionPolicy::fromHub(SentrySdk::getCurrentHub());

        $collection = $policy->getDataCollection();
        if ($collection === null || ($collection->getHttpHeaders()['request']->isOff()
            && $collection->getCookies()->isOff()
            && $policy->getHttpBodyLimit(HttpMessageType::incomingRequest()) === null)) {
            return [];
        }

        $request = (new HypervelRequestFetcher)->fetchRequest();
        if ($request === null) {
            return [];
        }

        return HttpSpanDataCollector::collectServerRequest($policy, $request);
    }

    /**
     * Hydrate the transaction with response data.
     */
    private function hydrateResponseData(Transaction $transaction, Response $response): void
    {
        $transaction->setHttpStatus($response->getStatusCode());
        $transaction->setData([
            'http.response.status_code' => $response->getStatusCode(),
        ]);

        $transaction->setData($this->collectResponseData($response));
    }

    /**
     * Collect the response data for the transaction.
     *
     * @return array<string, mixed>
     */
    private function collectResponseData(Response $response): array
    {
        $policy = DataCollectionPolicy::fromHub(SentrySdk::getCurrentHub());

        $collection = $policy->getDataCollection();
        if ($collection === null) {
            return [];
        }

        $type = HttpMessageType::outgoingResponse();
        $data = [];
        if (! $collection->getHttpHeaders()['response']->isOff()) {
            $headers = $this->httpData->headers($policy, $type, $response->headers->all());
            $data = HttpSpanDataCollector::collectHeaders($policy, $type, $headers);
        }
        if (! $collection->getCookies()->isOff()) {
            $cookies = [];
            foreach ($response->headers->getCookies() as $cookie) {
                $cookies[] = [$cookie->getName(), $this->httpData->cookie($cookie->getName(), $cookie->getValue())];
            }
            $data += HttpSpanDataCollector::collectCookiePairs($policy, $type, $cookies);
        }
        if ($policy->getHttpBodyLimit($type) !== null && ! $response->headers->hasCacheControlDirective('no-store')) {
            $body = HttpBodyCollector::collect($policy, $type, $response->getContent(), (string) $response->headers->get('Content-Type'));
            $data += $this->httpData->spanBody($type, $body);
        }

        return $data;
    }

    /**
     * Finish the current transaction.
     */
    public function finishTransaction(): void
    {
        if ($this->transaction === null) {
            return;
        }

        // Make sure we set the transaction and not have a child span in the Sentry SDK.
        // If the transaction is not on the scope during finish, the trace.context is wrong.
        SentrySdk::getCurrentHub()->setSpan($this->transaction);

        $this->transaction->finish();
        $this->transaction = null;
    }

    /**
     * Mark that a route was matched.
     */
    private function internalSignalRouteWasMatched(): void
    {
        $this->didRouteMatch = true;
    }

    /**
     * Determine if the route should be ignored and the transaction discarded.
     */
    private function shouldRouteBeIgnored(): bool
    {
        // If a route has not been matched we ignore unless we are configured to trace missing routes
        return ! $this->didRouteMatch && ! $this->traceMissingRoutes;
    }

    /**
     * Signal that a route was matched for the current request.
     */
    public static function signalRouteWasMatched(): void
    {
        if (! app()->bound(self::class)) {
            return;
        }

        app(self::class)->internalSignalRouteWasMatched();
    }
}
