<?php

declare(strict_types=1);

namespace Hypervel\Reverb;

use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\FailureReporter as SupportFailureReporter;
use Swoole\Coroutine\CanceledException;
use Throwable;

class FailureReporter
{
    /**
     * Report a contained failure without allowing reporting to escape.
     */
    public static function report(Throwable $throwable): void
    {
        // @phpstan-ignore hypervel.cancellation.exactType (a terminal reporter: a cleanup failure carrying cancellation is still reported)
        if ($throwable instanceof CanceledException) {
            return;
        }

        try {
            app(ExceptionHandler::class)->report($throwable);
        } catch (Throwable $reportingFailure) {
            SupportFailureReporter::log($throwable, $reportingFailure);
        }
    }

    /**
     * Report a non-cancellation failure and propagate any cancellation.
     *
     * @internal
     */
    public static function reportUnlessCanceled(Throwable $throwable): void
    {
        if (Coroutine::causedByCancellation($throwable)) {
            throw $throwable;
        }

        try {
            app(ExceptionHandler::class)->report($throwable);
        } catch (Throwable $reportingFailure) {
            if (Coroutine::causedByCancellation($reportingFailure)) {
                throw $reportingFailure;
            }

            SupportFailureReporter::log($throwable, $reportingFailure);
        }
    }
}
