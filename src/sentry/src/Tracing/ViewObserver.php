<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Tracing;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\View\View;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Sentry\Features\Concerns\WorksWithSpans;
use Sentry\SentrySdk;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanStatus;
use Throwable;

use function array_last;
use function array_pop;
use function str_starts_with;
use function strlen;
use function substr;

/** @internal */
final readonly class ViewObserver
{
    use WorksWithSpans;

    public function __construct(private Application $app)
    {
    }

    public function start(View $view): void
    {
        $parentSpan = $this->getParentSpanIfSampled();

        if ($parentSpan === null) {
            return;
        }

        $name = $view->name();
        $basePath = $this->app->projectPath();
        if (str_starts_with($name, $basePath . DIRECTORY_SEPARATOR)) {
            $name = substr($name, strlen($basePath));
        }

        $span = $parentSpan->startChild(
            SpanContext::make()
                ->setOp('view.render')
                ->setOrigin('auto.view')
                ->setDescription($name)
        );

        TracingState::current()->views[] = ['view' => $view, 'span' => $span, 'parent' => $parentSpan];
        SentrySdk::getCurrentHub()->setSpan($span);
    }

    public function finish(View $view, ?Throwable $exception): void
    {
        $state = TracingState::existing();
        // An earlier observer can fail before this one starts.
        if ($state === null || $state->views === [] || array_last($state->views)['view'] !== $view) {
            return;
        }

        $entry = array_pop($state->views);
        $span = $entry['span'];

        try {
            if ($exception !== null && $span->getStatus() === null) {
                $span->setStatus(
                    Coroutine::causedByCancellation($exception)
                        ? $this->cancellationStatus($exception)
                        : SpanStatus::internalError()
                );
            }

            $span->finish();
        } finally {
            SentrySdk::getCurrentHub()->setSpan($entry['parent']);
        }
    }
}
