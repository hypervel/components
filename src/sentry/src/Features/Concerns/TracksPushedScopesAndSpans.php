<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Features\Concerns;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Sentry\Features\FeatureState;
use Sentry\SentrySdk;
use Sentry\State\Scope;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanStatus;

use function array_pop;

/**
 * Track pushed scopes and spans using coroutine-local storage.
 *
 * Operation-local spans are tracked by key without becoming current on the Hub.
 */
trait TracksPushedScopesAndSpans
{
    /**
     * Push a span onto the coroutine-local stack and set it as current on the hub.
     */
    protected function pushSpan(Span $span): void
    {
        $hub = SentrySdk::getCurrentHub();

        $this->trackingState()->spans[static::class][] = ['span' => $span, 'parent' => $hub->getSpan()];
        $hub->setSpan($span);
    }

    /**
     * Push a scope onto the hub and track the count in coroutine-local storage.
     */
    protected function pushScope(): Scope
    {
        $scope = SentrySdk::getCurrentHub()->pushScope();

        $state = $this->trackingState();
        $state->scopeCounts[static::class] = ($state->scopeCounts[static::class] ?? 0) + 1;

        return $scope;
    }

    /**
     * Track an operation-local span without making it current on the Hub.
     */
    protected function trackLocalSpan(string $key, Span $span): void
    {
        $this->trackingState()->localSpans[static::class][$key] = $span;
    }

    /**
     * Pop a span from the coroutine-local stack and restore the parent span.
     */
    protected function maybePopSpan(): ?Span
    {
        $state = FeatureState::existing();

        if (empty($state->spans[static::class])) {
            return null;
        }

        $entry = array_pop($state->spans[static::class]);
        SentrySdk::getCurrentHub()->setSpan($entry['parent']);

        return $entry['span'];
    }

    /**
     * Pop a scope from the hub if one was pushed in this coroutine.
     */
    protected function maybePopScope(): void
    {
        $state = FeatureState::existing();

        if (empty($state->scopeCounts[static::class])) {
            return;
        }

        --$state->scopeCounts[static::class];
        SentrySdk::getCurrentHub()->popScope();
    }

    /**
     * Finish the current span if one exists on the coroutine-local stack.
     */
    protected function maybeFinishSpan(?SpanStatus $status = null): ?Span
    {
        $span = $this->maybePopSpan();

        if ($span === null) {
            return null;
        }

        if ($status !== null) {
            $span->setStatus($status);
        }

        $span->finish();

        return $span;
    }

    /**
     * Finish an operation-local span by key if one exists.
     */
    protected function maybeFinishLocalSpan(string $key, ?SpanStatus $status = null): ?Span
    {
        $state = FeatureState::existing();

        if ($state === null || ($span = $state->localSpans[static::class][$key] ?? null) === null) {
            return null;
        }

        unset($state->localSpans[static::class][$key]);

        if ($status !== null) {
            $span->setStatus($status);
        }

        $span->finish();

        return $span;
    }

    /**
     * Register cleanup once per integration in the order it started work.
     */
    private function trackingState(): FeatureState
    {
        $state = FeatureState::current();

        if (! isset($state->cleanupRegistered[static::class]) && Coroutine::inCoroutine()) {
            $state->cleanupRegistered[static::class] = true;
            Coroutine::defer(static function () use ($state): void {
                $active = FeatureState::existing() === $state;

                foreach ($state->localSpans[static::class] ?? [] as $span) {
                    self::finishAbandonedSpan($span);
                }

                while (! empty($state->spans[static::class])) {
                    $entry = array_pop($state->spans[static::class]);

                    if ($active) {
                        SentrySdk::getCurrentHub()->setSpan($entry['parent']);
                    }

                    self::finishAbandonedSpan($entry['span']);
                }

                if ($active) {
                    while (! empty($state->scopeCounts[static::class])) {
                        --$state->scopeCounts[static::class];
                        SentrySdk::getCurrentHub()->popScope();
                    }
                }

                unset(
                    $state->spans[static::class],
                    $state->localSpans[static::class],
                    $state->scopeCounts[static::class],
                    $state->cleanupRegistered[static::class],
                );
            });
        }

        return $state;
    }

    /**
     * Mark a span without a terminal event as failed.
     */
    private static function finishAbandonedSpan(Span $span): void
    {
        if ($span->getEndTimestamp() === null) {
            $span->setStatus(SpanStatus::internalError());
            $span->finish();
        }
    }
}
