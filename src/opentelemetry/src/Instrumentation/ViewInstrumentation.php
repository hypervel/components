<?php

declare(strict_types=1);

namespace Hypervel\OpenTelemetry\Instrumentation;

use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\OpenTelemetry\Support\LogContextScopeFactory;
use Hypervel\OpenTelemetry\Support\TelemetryStacks;
use Hypervel\OpenTelemetry\Support\ViewTelemetryState;
use Hypervel\View\Factory;
use OpenTelemetry\API\Common\Time\ClockInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use Throwable;

use function array_pop;
use function end;

class ViewInstrumentation extends AbstractInstrumentation
{
    protected const string DURATION_METRIC = 'hypervel.view.render.duration';

    protected const string VIEW_ATTRIBUTE = 'hypervel.view.name';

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

    protected ?HistogramInterface $duration = null;

    /**
     * Create view instrumentation.
     */
    public function __construct(
        protected Factory $views,
        protected TracerProviderInterface $tracerProvider,
        protected MeterProviderInterface $meterProvider,
        protected ClockInterface $clock,
        protected LogContextScopeFactory $logContextScopes,
    ) {
    }

    /**
     * Register view observers and instruments.
     */
    protected function registerInstrumentation(): void
    {
        if ($this->tracesEnabled()) {
            $this->tracer = $this->tracerProvider->getTracer('hypervel.view', schemaUrl: $this->schemaUrl());
        }

        if ($this->metricEnabled(self::DURATION_METRIC)) {
            $this->duration = $this->meterProvider
                ->getMeter('hypervel.view', schemaUrl: $this->schemaUrl())
                ->createHistogram(
                    self::DURATION_METRIC,
                    's',
                    'Duration of view renders.',
                    ['ExplicitBucketBoundaries' => self::DURATION_BOUNDARIES],
                );
        }

        if ($this->tracer === null && $this->duration === null) {
            return;
        }

        $this->views->observeRendering(function (ViewContract $view): void {
            $this->start($view);
        });
        $this->views->observeRendered(function (ViewContract $view, ?Throwable $exception): void {
            $this->finish($view, $exception);
        });
    }

    /**
     * Start view-render telemetry.
     */
    protected function start(ViewContract $view): void
    {
        $viewName = $view->name();
        $startedAt = $this->clock->now();
        $parent = Context::getCurrent();
        $context = $parent;
        $span = null;
        $scope = null;
        $attributes = [self::VIEW_ATTRIBUTE => $viewName];

        if ($this->tracer !== null) {
            $span = $this->tracer
                ->spanBuilder("view {$viewName}")
                ->setSpanKind(SpanKind::KIND_INTERNAL)
                ->setParent($parent)
                ->setStartTimestamp($startedAt)
                ->setAttributes($attributes)
                ->startSpan();
            $context = $span->storeInContext($parent);
            $scope = $context->activate();
        }

        $state = new ViewTelemetryState(
            $view,
            $startedAt,
            $context,
            $span,
            $scope,
            null,
            $attributes,
        );
        TelemetryStacks::current()->views[] = $state;

        if ($span !== null) {
            $state->logContextScope = $this->logContextScopes->activate($span->getContext());
        }
    }

    /**
     * Complete view-render telemetry.
     */
    protected function finish(ViewContract $view, ?Throwable $exception): void
    {
        $state = $this->takeState($view);

        if ($state === null) {
            return;
        }

        $finishedAt = $this->clock->now();
        $failure = null;
        $outcome = [];

        // A directly canceled render produced no result.
        if (! $this->isDirectCancellation($exception)) {
            $failure = $exception;
            $outcome['result'] = $failure === null ? 'success' : 'failure';

            if ($failure !== null) {
                $outcome[ErrorAttributes::ERROR_TYPE] = $failure::class;
            }
        }

        try {
            if ($state->span?->isRecording()) {
                $state->span->setAttributes($outcome);

                if ($failure !== null) {
                    $state->span->recordException($failure);
                    $state->span->setStatus(StatusCode::STATUS_ERROR);
                }
            }

            $this->duration?->record(
                ($finishedAt - $state->startedAt) / ClockInterface::NANOS_PER_SECOND,
                $state->attributes + $outcome,
                $state->context,
            );
        } finally {
            $state->logContextScope?->close();
            $state->scope?->detach();
            $state->span?->end($finishedAt);
        }
    }

    /**
     * Remove and return the matching top view-render state.
     */
    protected function takeState(ViewContract $view): ?ViewTelemetryState
    {
        $stacks = TelemetryStacks::existing();

        if ($stacks === null || $stacks->views === [] || end($stacks->views)->view !== $view) {
            return null;
        }

        $state = array_pop($stacks->views);
        $stacks->forgetIfEmpty();

        return $state;
    }
}
