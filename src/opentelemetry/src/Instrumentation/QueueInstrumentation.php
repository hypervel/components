<?php

declare(strict_types=1);

namespace Hypervel\OpenTelemetry\Instrumentation;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Coroutine\Coroutine;
use Hypervel\OpenTelemetry\Integrations\Tenancy\TenancyIntegration;
use Hypervel\OpenTelemetry\Support\ExceptionContextRegistry;
use Hypervel\OpenTelemetry\Support\LogContextScopeFactory;
use Hypervel\OpenTelemetry\Support\OperationOrigin;
use Hypervel\OpenTelemetry\Support\ProcessIdentity;
use Hypervel\OpenTelemetry\Support\QueueConsumerState;
use Hypervel\OpenTelemetry\Support\QueueProducerState;
use Hypervel\OpenTelemetry\Support\QueueProducerStateStore;
use Hypervel\Queue\Events\JobAttempted;
use Hypervel\Queue\Events\JobExceptionOccurred;
use Hypervel\Queue\Events\JobFailed;
use Hypervel\Queue\Events\JobPayloadFinalizing;
use Hypervel\Queue\Events\JobProcessing;
use Hypervel\Queue\Events\JobQueued;
use Hypervel\Queue\Events\JobQueueingCanceled;
use Hypervel\Queue\Events\JobQueueingFailed;
use Hypervel\Queue\Events\JobTimedOut;
use Hypervel\Queue\Events\OutboxBatchDelivered;
use Hypervel\Queue\Events\OutboxBatchDeliveryFailed;
use Hypervel\Queue\Queue;
use Hypervel\Queue\QueueManager;
use Hypervel\Queue\TimeoutExceededException;
use JsonException;
use OpenTelemetry\API\Behavior\LogsMessagesTrait;
use OpenTelemetry\API\Common\Time\ClockInterface;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Metrics\ObserverInterface;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\Propagation\ArrayAccessGetterSetter;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use Throwable;
use WeakMap;

use function array_filter;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function strlen;

class QueueInstrumentation extends AbstractInstrumentation
{
    use LogsMessagesTrait;

    // Development-status conventions are defined here rather than imported, because
    // the sem-conv package removes renamed incubating constants in minor releases.
    protected const string SENT_MESSAGES_METRIC = 'messaging.client.sent.messages';

    protected const string SEND_DURATION_METRIC = 'messaging.client.operation.duration';

    protected const string CONSUMED_MESSAGES_METRIC = 'messaging.client.consumed.messages';

    protected const string PROCESS_DURATION_METRIC = 'messaging.process.duration';

    protected const string SYSTEM_NAME_ATTRIBUTE = 'messaging.system.name';

    protected const string DESTINATION_NAME_ATTRIBUTE = 'messaging.destination.name';

    protected const string OPERATION_NAME_ATTRIBUTE = 'messaging.operation.name';

    protected const string OPERATION_TYPE_ATTRIBUTE = 'messaging.operation.type';

    protected const string MESSAGE_ID_ATTRIBUTE = 'messaging.message.id';

    protected const string MESSAGE_ENVELOPE_SIZE_ATTRIBUTE = 'messaging.message.envelope.size';

    protected const string OPERATION_TYPE_SEND = 'send';

    protected const string OPERATION_TYPE_PROCESS = 'process';

    protected const string SYSTEM_NAME_AWS_SQS = 'aws.sqs';

    protected const string DEPTH_METRIC = 'hypervel.queue.jobs';

    protected const string OUTBOX_DELIVERED_METRIC = 'hypervel.queue.outbox.delivered.messages';

    protected const string OUTBOX_DURATION_METRIC = 'hypervel.queue.outbox.delivery.duration';

    protected const string OUTBOX_LATENCY_METRIC = 'hypervel.queue.outbox.delivery.latency';

    protected const string CONNECTION_ATTRIBUTE = 'hypervel.queue.connection';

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

    protected ?TracerInterface $tracer = null;

    protected ?CounterInterface $sentMessages = null;

    protected ?HistogramInterface $sendDuration = null;

    protected ?CounterInterface $consumedMessages = null;

    protected ?HistogramInterface $processDuration = null;

    protected ?CounterInterface $outboxDelivered = null;

    protected ?HistogramInterface $outboxDuration = null;

    protected ?HistogramInterface $outboxLatency = null;

    protected bool $propagation = false;

    /** @var array<array-key, string> */
    protected array $connectionDrivers = [];

    /** @var array<array-key, true> */
    protected array $syncConnections = [];

    /** @var WeakMap<Job, QueueConsumerState> */
    protected WeakMap $consumerStates;

    /**
     * Create queue instrumentation.
     */
    public function __construct(
        protected Dispatcher $events,
        protected Repository $config,
        protected QueueManager $queues,
        protected TracerProviderInterface $tracerProvider,
        protected MeterProviderInterface $meterProvider,
        protected ClockInterface $clock,
        protected TextMapPropagatorInterface $propagator,
        protected ExceptionContextRegistry $exceptionContexts,
        protected OperationOrigin $origins,
        protected ProcessIdentity $identity,
        protected LogContextScopeFactory $logContextScopes,
        protected ?TenancyIntegration $tenancy = null,
    ) {
        $this->consumerStates = new WeakMap;
    }

    /**
     * Register queue listeners, propagation, and instruments.
     */
    protected function registerInstrumentation(): void
    {
        $this->propagation = $this->options->enabled('propagation');

        if ($this->tracesEnabled()) {
            $this->tracer = $this->tracerProvider->getTracer('hypervel.queue', schemaUrl: $this->schemaUrl());
        }

        $this->registerMetrics();
        $this->registerOutboxMetrics();

        $producerMetrics = $this->sentMessages !== null || $this->sendDuration !== null;
        $producerTelemetry = $this->tracer !== null || $producerMetrics;
        $consumerCompletion = $this->tracer !== null
            || $this->propagation
            || $this->processDuration !== null;
        $consumerStart = $consumerCompletion || $this->consumedMessages !== null;

        if ($this->tracer !== null || $this->propagation || $producerTelemetry || $consumerStart) {
            $this->connectionDrivers = $this->connectionDrivers();

            foreach ($this->connectionDrivers as $connection => $driver) {
                if ($driver === 'sync') {
                    $this->syncConnections[$connection] = true;
                }
            }
        }

        if ($producerTelemetry || $this->propagation) {
            $this->events->listen(JobPayloadFinalizing::class, function (JobPayloadFinalizing $event): void {
                $this->finalizePayload($event);
            });
        }

        if ($producerTelemetry) {
            $this->events->listen(JobQueued::class, function (JobQueued $event): void {
                $this->finishProducer($event->payload);
            });
            $this->events->listen(JobQueueingFailed::class, function (JobQueueingFailed $event): void {
                $this->finishProducer($event->payload, $event->exception, $event->sendAttempted);
            });
            $this->events->listen(JobQueueingCanceled::class, function (JobQueueingCanceled $event): void {
                // A queued job keeps its success; otherwise only a cleanup failure carrying the cancellation is one.
                $this->finishProducer(
                    $event->payload,
                    $event->exception ?? ($event->queued || $this->isDirectCancellation($event->cancellation) ? null : $event->cancellation),
                    $event->sendAttempted,
                );
            });
        }

        if ($this->propagation) {
            $this->registerLocalPropagation();
        }

        if ($consumerStart) {
            $this->events->listen(JobProcessing::class, function (JobProcessing $event): void {
                $this->startConsumer($event);
            });
        }

        if ($consumerCompletion) {
            $this->events->listen(JobAttempted::class, function (JobAttempted $event): void {
                $this->finishConsumer($event);
            });

            if ($this->tracer !== null || $this->processDuration !== null) {
                $this->events->listen(JobExceptionOccurred::class, function (JobExceptionOccurred $event): void {
                    $this->recordConsumerError($event->job, $event->exception);
                });
                $this->events->listen(JobFailed::class, function (JobFailed $event): void {
                    $this->recordConsumerError($event->job, $event->exception);
                });
                $this->events->listen(JobTimedOut::class, function (JobTimedOut $event): void {
                    $this->recordConsumerTimeout($event->job);
                });
            }
        }

        $this->registerDepthMetric();
    }

    /**
     * Create enabled queue metric instruments.
     */
    protected function registerMetrics(): void
    {
        $meter = null;

        if ($this->metricEnabled(self::SENT_MESSAGES_METRIC)) {
            $meter = $this->meterProvider->getMeter('hypervel.queue', schemaUrl: $this->schemaUrl());
            $this->sentMessages = $meter->createCounter(
                self::SENT_MESSAGES_METRIC,
                '{message}',
                'The number of messages the producer attempted to send.',
            );
        }

        if ($this->metricEnabled(self::SEND_DURATION_METRIC)) {
            $meter ??= $this->meterProvider->getMeter('hypervel.queue', schemaUrl: $this->schemaUrl());
            $this->sendDuration = $meter->createHistogram(
                self::SEND_DURATION_METRIC,
                's',
                'Duration of messaging send operations.',
                ['ExplicitBucketBoundaries' => self::DURATION_BOUNDARIES],
            );
        }

        if ($this->metricEnabled(self::CONSUMED_MESSAGES_METRIC)) {
            $meter ??= $this->meterProvider->getMeter('hypervel.queue', schemaUrl: $this->schemaUrl());
            $this->consumedMessages = $meter->createCounter(
                self::CONSUMED_MESSAGES_METRIC,
                '{message}',
                'The number of messages delivered to consumers.',
            );
        }

        if ($this->metricEnabled(self::PROCESS_DURATION_METRIC)) {
            $meter ??= $this->meterProvider->getMeter('hypervel.queue', schemaUrl: $this->schemaUrl());
            $this->processDuration = $meter->createHistogram(
                self::PROCESS_DURATION_METRIC,
                's',
                'Duration of messaging process operations.',
                ['ExplicitBucketBoundaries' => self::DURATION_BOUNDARIES],
            );
        }
    }

    /**
     * Register outbox delivery metrics without observing or resolving ordinary queue operations.
     */
    protected function registerOutboxMetrics(): void
    {
        $meter = null;

        if ($this->metricEnabled(self::OUTBOX_DELIVERED_METRIC)) {
            $meter = $this->meterProvider->getMeter('hypervel.queue', schemaUrl: $this->schemaUrl());
            $this->outboxDelivered = $meter->createCounter(self::OUTBOX_DELIVERED_METRIC, '{message}', 'Outbox messages confirmed by their destination queue.');
        }

        if ($this->metricEnabled(self::OUTBOX_DURATION_METRIC)) {
            $meter ??= $this->meterProvider->getMeter('hypervel.queue', schemaUrl: $this->schemaUrl());
            $this->outboxDuration = $meter->createHistogram(
                self::OUTBOX_DURATION_METRIC,
                's',
                'Duration of outbox connection batch publication.',
                ['ExplicitBucketBoundaries' => self::DURATION_BOUNDARIES],
            );
        }

        if ($this->metricEnabled(self::OUTBOX_LATENCY_METRIC)) {
            $meter ??= $this->meterProvider->getMeter('hypervel.queue', schemaUrl: $this->schemaUrl());
            $this->outboxLatency = $meter->createHistogram(
                self::OUTBOX_LATENCY_METRIC,
                's',
                'Age of the oldest eligible message at the start of each outbox connection publication batch.',
                ['ExplicitBucketBoundaries' => [1, 5, 10, 30, 60, 300, 600, 1800, 3600]],
            );
        }

        if ($meter !== null) {
            $this->events->listen([OutboxBatchDelivered::class, OutboxBatchDeliveryFailed::class], function (OutboxBatchDelivered|OutboxBatchDeliveryFailed $event): void {
                $this->recordOutboxDelivery($event);
            });
        }
    }

    /**
     * Record confirmed acceptance separately from publication or settlement failure.
     */
    protected function recordOutboxDelivery(OutboxBatchDelivered|OutboxBatchDeliveryFailed $event): void
    {
        $attributes = [
            self::CONNECTION_ATTRIBUTE => $event->connectionName,
            'hypervel.queue.outbox.database' => $event->database,
        ];

        if ($event->accepted > 0) {
            $this->outboxDelivered?->add($event->accepted, $attributes);
        }

        $this->outboxLatency?->record($event->oldestEligibleAge, $attributes);

        if ($event instanceof OutboxBatchDeliveryFailed) {
            $attributes[ErrorAttributes::ERROR_TYPE] = $event->exception::class;
        }

        $this->outboxDuration?->record($event->duration, $attributes);
    }

    /**
     * Inject propagation and start a persistent producer span.
     */
    protected function finalizePayload(JobPayloadFinalizing $event): void
    {
        $payload = null;
        $parent = Context::getCurrent();
        $context = $parent;
        $span = null;
        $uuid = null;
        $attributes = $this->tracer !== null || $this->sentMessages !== null || $this->sendDuration !== null
            ? $this->attributes(
                $event->connectionName,
                $event->queue,
                'enqueue',
                self::OPERATION_TYPE_SEND,
            )
            : [];
        $startedAt = 0;
        $finalPayload = $event->payload;

        if ($this->tracer !== null) {
            $payload = $event->payload();
            $uuid = $payload['uuid'] ?? null;
            $uuid = is_string($uuid) ? $uuid : null;

            $startedAt = $this->clock->now();
            $span = $this->tracer
                ->spanBuilder($this->spanName('enqueue', $event->queue))
                ->setSpanKind(SpanKind::KIND_PRODUCER)
                ->setParent($parent)
                ->setStartTimestamp($startedAt)
                ->setAttributes($attributes)
                ->startSpan();
            $context = $span->storeInContext($parent);
        } elseif ($this->sendDuration !== null) {
            $startedAt = $this->clock->now();
        }

        try {
            if ($this->propagation) {
                $payload ??= $event->payload();
                $uuid ??= is_string($payload['uuid'] ?? null) ? $payload['uuid'] : null;
                $this->propagator->inject($payload, ArrayAccessGetterSetter::getInstance(), $context);
                $finalPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }

            if ($span?->isRecording()) {
                if ($uuid !== null) {
                    $span->setAttribute(self::MESSAGE_ID_ATTRIBUTE, $uuid);
                }

                $span->setAttribute(
                    self::MESSAGE_ENVELOPE_SIZE_ATTRIBUTE,
                    strlen($finalPayload),
                );

                if ($payload !== null) {
                    $this->tenancy?->attachToQueueProducerSpan($span, $payload);
                }
            }
        } catch (Throwable $exception) {
            // The job never reached the queue backend, and no later event can find this state.
            if ($span !== null || $this->sendDuration !== null) {
                $this->completeProducer(
                    new QueueProducerState($startedAt, $context, $span, $attributes, $uuid),
                    $this->isDirectCancellation($exception) ? null : $exception,
                    sendAttempted: false,
                );
            }

            throw $exception;
        }

        if ($span !== null || $this->sentMessages !== null || $this->sendDuration !== null) {
            $state = new QueueProducerState($startedAt, $context, $span, $attributes, $uuid);
            QueueProducerStateStore::current()->put($finalPayload, $state);
        }

        $event->payload = $finalPayload;
    }

    /**
     * Complete persistent producer telemetry.
     */
    protected function finishProducer(string $payload, ?Throwable $exception = null, bool $sendAttempted = true): void
    {
        $store = QueueProducerStateStore::current();
        $state = $store->take($payload);

        if ($state === null && ($uuid = $this->payloadUuid($payload)) !== null) {
            $state = $store->takeUuid($uuid);
        }

        if ($state === null) {
            return;
        }

        $this->completeProducer($state, $exception, $sendAttempted);
    }

    /**
     * Complete producer telemetry from its started state.
     */
    protected function completeProducer(QueueProducerState $state, ?Throwable $exception, bool $sendAttempted): void
    {
        $finishedAt = $state->span === null && $this->sendDuration === null
            ? 0
            : $this->clock->now();
        $errorType = $exception === null ? null : $exception::class;
        $attributes = $errorType === null
            ? $state->attributes
            : $state->attributes + [ErrorAttributes::ERROR_TYPE => $errorType];

        try {
            if ($exception !== null && $state->span !== null) {
                $state->span->recordException($exception);
                $state->span->setAttribute(ErrorAttributes::ERROR_TYPE, $errorType);
                $state->span->setStatus(StatusCode::STATUS_ERROR);
                $this->exceptionContexts->associate(
                    $exception,
                    $state->context,
                    $this->origins->resolve($state->context, $this->identity),
                );
            }

            if ($sendAttempted) {
                $this->sentMessages?->add(1, $attributes, $state->context);
            }

            $this->sendDuration?->record(
                ($finishedAt - $state->startedAt) / ClockInterface::NANOS_PER_SECOND,
                $attributes,
                $state->context,
            );
        } finally {
            $state->span?->end($finishedAt);
        }
    }

    /**
     * Return a framework UUID from a rewritten terminal payload.
     */
    protected function payloadUuid(string $payload): ?string
    {
        try {
            $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) && is_string($decoded['uuid'] ?? null)
            ? $decoded['uuid']
            : null;
    }

    /**
     * Register flat propagation for local asynchronous queue drivers.
     */
    protected function registerLocalPropagation(): void
    {
        $localConnections = array_filter(
            $this->connectionDrivers,
            static fn (string $driver): bool => $driver === 'background' || $driver === 'deferred',
        );

        if ($localConnections === []) {
            return;
        }

        Queue::createPayloadUsing(function (string $connection, ?string $queue, array $payload) use ($localConnections): array {
            if (! isset($localConnections[$connection])) {
                return [];
            }

            $carrier = [];
            $this->propagator->inject(
                $carrier,
                ArrayAccessGetterSetter::getInstance(),
                Context::getCurrent(),
            );

            return $carrier;
        });
    }

    /**
     * Start consumer telemetry when a job reaches application processing.
     */
    protected function startConsumer(JobProcessing $event): void
    {
        $startedAt = $this->tracer === null && $this->processDuration === null
            ? 0
            : $this->clock->now();
        $ambient = Context::getCurrent();
        // Background and deferred also consume SyncJob instances, so configured driver identity is authoritative.
        $extractPropagation = $this->propagation && ! isset($this->syncConnections[$event->connectionName]);
        $producerContext = $extractPropagation
            ? $this->propagator->extract(
                $event->job->payload(),
                ArrayAccessGetterSetter::getInstance(),
                Context::getRoot(),
            )
            : Context::getRoot();
        $producerSpanContext = $extractPropagation
            ? Span::fromContext($producerContext)->getContext()
            : null;
        $context = $ambient;
        $span = null;
        $scope = null;
        $queue = null;
        $attributes = [];

        if ($this->tracer !== null || $this->consumedMessages !== null || $this->processDuration !== null) {
            $queue = $event->job->getQueue();
            $attributes = $this->attributes(
                $event->connectionName,
                $queue,
                'process',
                self::OPERATION_TYPE_PROCESS,
            );
        }

        if ($this->tracer !== null) {
            $ambientSpanContext = Span::fromContext($ambient)->getContext();
            $parent = ! $ambientSpanContext->isValid() && $producerSpanContext?->isValid()
                ? $producerContext
                : $ambient;
            $builder = $this->tracer
                ->spanBuilder($this->spanName('process', $queue))
                ->setSpanKind(SpanKind::KIND_CONSUMER)
                ->setParent($parent)
                ->setStartTimestamp($startedAt)
                ->setAttributes($attributes);

            if ($ambientSpanContext->isValid() && $producerSpanContext?->isValid()) {
                $builder->addLink($producerSpanContext);
            }

            $span = $builder->startSpan();
            $context = $this->origins->withOrigin($span->storeInContext($parent), OperationOrigin::JOB);
            $scope = $context->activate();
        } elseif ($producerSpanContext?->isValid()) {
            $context = $this->origins->withOrigin($producerContext, OperationOrigin::JOB);
            $scope = $context->activate();
        }

        // JobAttempted must be able to close the scope if a job accessor throws.
        if ($scope !== null || $this->processDuration !== null) {
            $state = $this->consumerStates[$event->job] = new QueueConsumerState(
                $startedAt,
                $context,
                $span,
                $scope,
                null,
                $attributes,
            );

            if ($span !== null) {
                $state->logContextScope = $this->logContextScopes->activate($span->getContext());
            } elseif ($producerSpanContext?->isValid()) {
                $state->logContextScope = $this->logContextScopes->activate($producerSpanContext);
            }
        }

        if ($span?->isRecording()) {
            if (($uuid = $event->job->uuid()) !== null) {
                $span->setAttribute(self::MESSAGE_ID_ATTRIBUTE, $uuid);
            }

            $span->setAttribute(
                self::MESSAGE_ENVELOPE_SIZE_ATTRIBUTE,
                strlen($event->job->getRawBody()),
            );
            $this->tenancy?->attachToQueueConsumerSpan($span);
        }

        $this->consumedMessages?->add(1, $attributes, $context);
    }

    /**
     * Retain the first ordinary consumer failure.
     */
    protected function recordConsumerError(Job $job, Throwable $exception): void
    {
        $state = $this->consumerStates[$job] ?? null;

        if ($state === null || $state->completed || $state->errorType !== null) {
            return;
        }

        $state->exception = $exception;
        $state->errorType = $exception::class;
    }

    /**
     * Retain a timeout when no earlier failure explains the attempt.
     */
    protected function recordConsumerTimeout(Job $job): void
    {
        $state = $this->consumerStates[$job] ?? null;

        if ($state === null || $state->completed || $state->errorType !== null) {
            return;
        }

        $state->errorType = TimeoutExceededException::class;
    }

    /**
     * Complete consumer telemetry at the canonical attempt boundary.
     */
    protected function finishConsumer(JobAttempted $event): void
    {
        $state = $this->consumerStates[$event->job] ?? null;

        if ($state === null || $state->completed) {
            return;
        }

        $state->completed = true;
        unset($this->consumerStates[$event->job]);

        // A directly canceled attempt did not fail.
        if ($state->errorType === null && $event->exception !== null && ! $this->isDirectCancellation($event->exception)) {
            $state->exception = $event->exception;
            $state->errorType = $event->exception::class;
        }

        $finishedAt = $state->span === null && $this->processDuration === null
            ? 0
            : $this->clock->now();
        $attributes = $state->errorType === null
            ? $state->attributes
            : $state->attributes + [ErrorAttributes::ERROR_TYPE => $state->errorType];

        try {
            if ($state->span?->isRecording()) {
                if ($state->exception !== null) {
                    $state->span->recordException($state->exception);
                }

                if ($state->errorType !== null) {
                    $state->span->setAttribute(ErrorAttributes::ERROR_TYPE, $state->errorType);
                    $state->span->setStatus(StatusCode::STATUS_ERROR);
                }
            }

            if ($state->exception !== null && $state->span !== null) {
                $this->exceptionContexts->associate(
                    $state->exception,
                    $state->context,
                    $this->origins->resolve($state->context, $this->identity),
                );
            }

            $this->processDuration?->record(
                ($finishedAt - $state->startedAt) / ClockInterface::NANOS_PER_SECOND,
                $attributes,
                $state->context,
            );
        } finally {
            $state->logContextScope?->close();
            $state->scope?->detach();
            $state->span?->end($finishedAt);
        }
    }

    /**
     * Register collection-only queue depth in event worker zero.
     */
    protected function registerDepthMetric(): void
    {
        if (! $this->metricEnabled(self::DEPTH_METRIC)
            || $this->identity->type !== ProcessIdentity::EVENT
            || $this->identity->workerId !== 0
        ) {
            return;
        }

        /** @var array<string, list<string>> $targets */
        $targets = $this->options->get('depth_queues');
        $this->meterProvider
            ->getMeter('hypervel.queue', schemaUrl: $this->schemaUrl())
            ->createObservableGauge(
                self::DEPTH_METRIC,
                '{job}',
                'The number of jobs currently in a queue.',
                [],
                function (ObserverInterface $observer) use ($targets): void {
                    foreach ($targets as $connection => $queues) {
                        foreach ($queues as $queue) {
                            try {
                                $size = $this->queues->connection($connection)->size($queue);
                            } catch (Throwable $exception) {
                                if (Coroutine::causedByCancellation($exception)) {
                                    throw $exception;
                                }

                                self::logError('OpenTelemetry queue depth collection failed.', [
                                    'exception' => $exception,
                                    'connection' => $connection,
                                    'queue' => $queue,
                                ]);

                                continue;
                            }

                            $observer->observe($size, [
                                self::CONNECTION_ATTRIBUTE => $connection,
                                self::DESTINATION_NAME_ATTRIBUTE => $queue,
                            ]);
                        }
                    }
                },
            );
    }

    /**
     * Return low-cardinality attributes shared by queue spans and metrics.
     *
     * @return array<non-empty-string, string>
     */
    protected function attributes(
        string $connection,
        ?string $queue,
        string $operation,
        string $operationType,
    ): array {
        $attributes = [self::SYSTEM_NAME_ATTRIBUTE => $this->connectionDrivers[$connection] ?? 'unknown'];

        if ($queue !== null) {
            $attributes[self::DESTINATION_NAME_ATTRIBUTE] = $queue;
        }

        $attributes[self::OPERATION_NAME_ATTRIBUTE] = $operation;
        $attributes[self::OPERATION_TYPE_ATTRIBUTE] = $operationType;
        $attributes[self::CONNECTION_ATTRIBUTE] = $connection;

        return $attributes;
    }

    /**
     * Return configured connection drivers by connection name.
     *
     * @return array<array-key, string>
     */
    protected function connectionDrivers(): array
    {
        $drivers = [];

        foreach ($this->config->array('queue.connections') as $connection => $configuration) {
            $driver = is_array($configuration) ? ($configuration['driver'] ?? null) : null;

            if (is_string($driver)) {
                $drivers[$connection] = match ($driver) {
                    'beanstalkd' => 'beanstalk',
                    'sqs' => self::SYSTEM_NAME_AWS_SQS,
                    default => $driver,
                };
            }
        }

        return $drivers;
    }

    /**
     * Return a queue operation span name.
     *
     * @param non-empty-string $operation
     * @return non-empty-string
     */
    protected function spanName(string $operation, ?string $queue): string
    {
        return $queue === null || $queue === '' ? $operation : "{$operation} {$queue}";
    }
}
