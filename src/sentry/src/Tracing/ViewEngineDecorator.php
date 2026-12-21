<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Tracing;

use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\View\Engine;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Sentry\Features\Concerns\WorksWithSpans;
use Sentry\SentrySdk;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanStatus;
use Throwable;

use function basename;

final class ViewEngineDecorator implements Engine
{
    use WorksWithSpans;

    public const string CONTEXT_KEY = '__sentry.view_name';

    /**
     * Create a new view engine decorator instance.
     */
    public function __construct(
        private readonly Engine $engine,
    ) {
    }

    /**
     * Get the evaluated contents of the view.
     */
    public function get(string $path, array $data = []): string
    {
        $parentSpan = $this->getParentSpanIfSampled();

        // If there is no sampled span there is no need to wrap the engine call
        if ($parentSpan === null) {
            return $this->engine->get($path, $data);
        }

        $span = $parentSpan->startChild(
            SpanContext::make()
                ->setOp('view.render')
                ->setOrigin('auto.view')
                ->setDescription(CoroutineContext::get(self::CONTEXT_KEY, basename($path)))
        );

        SentrySdk::getCurrentHub()->setSpan($span);

        try {
            return $this->engine->get($path, $data);
        } catch (Throwable $exception) {
            // Keep a status that was set explicitly while the view was rendering
            if ($span->getStatus() === null) {
                $span->setStatus(
                    Coroutine::causedByCancellation($exception)
                        ? $this->cancellationStatus($exception)
                        : SpanStatus::internalError()
                );
            }

            throw $exception;
        } finally {
            $span->finish();

            SentrySdk::getCurrentHub()->setSpan($parentSpan);
        }
    }

    /**
     * Proxy method calls to the underlying engine.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        return $this->engine->{$name}(...$arguments);
    }
}
