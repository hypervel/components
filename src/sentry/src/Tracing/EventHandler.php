<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Tracing;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Events as DatabaseEvents;
use Hypervel\Routing\Events as RoutingEvents;
use Hypervel\Sentry\Features\Concerns\ResolvesEventOrigin;
use Hypervel\Sentry\Integration;
use RuntimeException;
use Sentry\DataCollection\DatabaseDataCollector;
use Sentry\DataCollection\DataCollectionPolicy;
use Sentry\SentrySdk;
use Sentry\Tracing\SpanContext;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function array_merge;
use function method_exists;
use function microtime;

class EventHandler
{
    use ResolvesEventOrigin;

    /**
     * Map event handlers to events.
     *
     * @var array<class-string, string>
     */
    protected static array $eventHandlerMap = [
        RoutingEvents\RouteMatched::class => 'routeMatched',
        DatabaseEvents\QueryExecuted::class => 'queryExecuted',
        RoutingEvents\ResponsePrepared::class => 'responsePrepared',
        RoutingEvents\PreparingResponse::class => 'responsePreparing',
        DatabaseEvents\TransactionBeginning::class => 'transactionBeginning',
        DatabaseEvents\TransactionCommitted::class => 'transactionCommitted',
        DatabaseEvents\TransactionRolledBack::class => 'transactionRolledBack',
    ];

    /**
     * Indicates if we should add SQL queries as spans.
     */
    private readonly bool $traceSqlQueries;

    /**
     * Indicates if we should add query bindings to query spans.
     */
    private readonly bool $traceSqlBindings;

    /**
     * Indicates if we should add SQL query origin data to query spans.
     */
    private readonly bool $traceSqlQueryOrigin;

    /**
     * The threshold in milliseconds to consider a SQL query origin.
     */
    private readonly int $traceSqlQueryOriginThresholdMs;

    /**
     * Create a new tracing event handler instance.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(array $config)
    {
        $this->traceSqlQueries = $config['sql_queries'] === true;
        $this->traceSqlBindings = $config['sql_bindings'] === true;
        $this->traceSqlQueryOrigin = $config['sql_origin'] === true;
        $this->traceSqlQueryOriginThresholdMs = $config['sql_origin_threshold_ms'];
    }

    /**
     * Attach all event handlers.
     *
     * @uses self::routeMatchedHandler()
     * @uses self::queryExecutedHandler()
     * @uses self::responsePreparedHandler()
     * @uses self::responsePreparingHandler()
     * @uses self::transactionBeginningHandler()
     * @uses self::transactionCommittedHandler()
     * @uses self::transactionRolledBackHandler()
     */
    public function subscribe(Dispatcher $dispatcher): void
    {
        foreach (static::$eventHandlerMap as $eventName => $handler) {
            if ($eventName === DatabaseEvents\QueryExecuted::class && ! $this->traceSqlQueries) {
                continue;
            }

            $dispatcher->listen($eventName, [$this, $handler]);
        }
    }

    /**
     * Pass through the event and capture any errors.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function __call(string $method, array $arguments): void
    {
        $handlerMethod = "{$method}Handler";

        if (! method_exists($this, $handlerMethod)) {
            throw new RuntimeException("Missing tracing event handler: {$handlerMethod}");
        }

        try {
            $this->{$handlerMethod}(...$arguments);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            // Ignore to prevent bubbling up errors in the SDK
        }
    }

    /**
     * Handle a route matched event.
     */
    protected function routeMatchedHandler(RoutingEvents\RouteMatched $match): void
    {
        $transaction = SentrySdk::getCurrentHub()->getTransaction();

        if ($transaction === null) {
            return;
        }

        [$transactionName, $transactionSource] = Integration::extractNameAndSourceForRoute($match->route);

        $transaction->setName($transactionName);
        $transaction->getMetadata()->setSource($transactionSource);
    }

    /**
     * Handle a query executed event.
     */
    protected function queryExecutedHandler(DatabaseEvents\QueryExecuted $query): void
    {
        if ($query->pretending) {
            return;
        }

        $parentSpan = $query->transactionLevel === 0
            ? null
            : TracingState::existing()?->transactionSpan($query);
        $parentSpan ??= SentrySdk::getCurrentHub()->getSpan();

        // If there is no sampled span there is no need to handle the event
        if ($parentSpan === null || ! $parentSpan->getSampled()) {
            return;
        }

        $now = microtime(true);
        $context = SpanContext::make()
            ->setOp('db.sql.query')
            ->setData([
                'db.name' => $query->connection->getDatabaseName(),
                'db.system' => $query->connection->getDriverName(),
                'server.address' => $query->connection->getConfig('host'),
                'server.port' => $query->connection->getConfig('port'),
            ])
            ->setOrigin('auto.db')
            ->setDescription($query->sql);

        if ($query->time === null) {
            $context
                ->setStartTimestamp($now)
                ->setEndTimestamp($now);
        } else {
            $context
                ->setStartTimestamp($now - $query->time / 1000)
                ->setEndTimestamp($now);
        }

        $policy = DataCollectionPolicy::fromHub(SentrySdk::getCurrentHub());

        // The data collection options replace the `sql_bindings` option
        if ($this->traceSqlBindings && $policy->isLegacyMode()) {
            $context->setData(array_merge($context->getData(), [
                'db.sql.bindings' => $query->bindings,
            ]));
        }

        $context->setData(array_merge($context->getData(), DatabaseDataCollector::collectQueryData($policy, $query->bindings)));

        if ($this->traceSqlQueryOrigin
            && $query->time !== null
            && $query->time >= $this->traceSqlQueryOriginThresholdMs) {
            $queryOrigin = $this->resolveEventOrigin();

            if ($queryOrigin !== null) {
                $context->setData(array_merge($context->getData(), $queryOrigin));
            }
        }

        $parentSpan->startChild($context);
    }

    /**
     * Handle a response prepared event.
     */
    protected function responsePreparedHandler(RoutingEvents\ResponsePrepared $event): void
    {
        TracingState::existing()?->popResponse()?->finish();
    }

    /**
     * Handle a response preparing event.
     */
    protected function responsePreparingHandler(RoutingEvents\PreparingResponse $event): void
    {
        $hub = SentrySdk::getCurrentHub();
        $parent = $event->response instanceof Response ? null : $hub->getSpan();

        if (! $parent?->getSampled()) {
            // The router still sends ResponsePrepared. Keep it paired with this skipped preparation.
            $state = TracingState::existing();

            if ($state !== null && $state->responses !== []) {
                $state->responses[] = null;
            }

            return;
        }

        $span = $parent->startChild(SpanContext::make()
            ->setOp('http.route.response')
            ->setOrigin('auto.http.server'));

        TracingState::current()->responses[] = ['span' => $span, 'parent' => $parent];
        $hub->setSpan($span);
    }

    /**
     * Handle a database transaction beginning event.
     */
    protected function transactionBeginningHandler(DatabaseEvents\TransactionBeginning $event): void
    {
        $parent = $event->transactionLevel === 1 ? null : TracingState::existing()?->transactionSpan($event);
        $parent ??= SentrySdk::getCurrentHub()->getSpan();

        if (! $parent?->getSampled()) {
            return;
        }

        $span = $parent->startChild(SpanContext::make()
            ->setOp('db.transaction')
            ->setOrigin('auto.db'));

        TracingState::current()->pushTransaction($event, $span);
    }

    /**
     * Handle a database transaction committed event.
     */
    protected function transactionCommittedHandler(DatabaseEvents\TransactionCommitted $event): void
    {
        TracingState::existing()?->finishTransaction($event);
    }

    /**
     * Handle a database transaction rolled back event.
     */
    protected function transactionRolledBackHandler(DatabaseEvents\TransactionRolledBack $event): void
    {
        TracingState::existing()?->finishTransaction($event);
    }
}
