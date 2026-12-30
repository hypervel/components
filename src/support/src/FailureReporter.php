<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function error_log;

/**
 * Report failures without letting a broken exception handler mask the original error or interrupt unrelated work.
 */
final class FailureReporter
{
    /**
     * Prevent construction of this static utility.
     */
    private function __construct()
    {
    }

    /**
     * Report a secondary failure without ever throwing.
     */
    public static function report(Throwable $exception): void
    {
        self::reportDisplaced($exception);
    }

    /**
     * Report a failure and propagate cancellation from the operation or its exception handler.
     */
    public static function reportUnlessCanceled(Throwable $exception): void
    {
        if (Coroutine::causedByCancellation($exception)) {
            throw $exception;
        }

        try {
            $container = Container::getInstance();

            if ($container->has(ExceptionHandler::class)) {
                $container->make(ExceptionHandler::class)->report($exception);

                return;
            }
        } catch (Throwable $reportingFailure) {
            if (Coroutine::causedByCancellation($reportingFailure)) {
                throw $reportingFailure;
            }
        }

        self::log($exception, $reportingFailure ?? null);
    }

    /**
     * Log the original failure and any distinct error raised while reporting it.
     *
     * @internal
     */
    public static function log(Throwable $exception, ?Throwable $reportingFailure = null): void
    {
        try {
            $message = (string) $exception;

            if ($reportingFailure !== null && $reportingFailure !== $exception) {
                $message .= PHP_EOL . (string) $reportingFailure;
            }

            error_log($message);
        } catch (Throwable) {
        }
    }

    /**
     * Keep the first ordinary failure and return any direct, wrapped, or reporting cancellation.
     *
     * @internal
     */
    public static function capture(?Throwable &$failure, Throwable $next): ?Throwable
    {
        if (Coroutine::causedByCancellation($next)) {
            return $next;
        }

        if ($failure === null) {
            $failure = $next;

            return null;
        }

        if ($failure === $next) {
            return null;
        }

        return self::reportDisplaced($next);
    }

    /**
     * Keep trying independent operations after a failure, but stop on cancellation.
     *
     * @internal
     */
    public static function captureOrThrowCancellation(?Throwable &$failure, Throwable $next): void
    {
        $cancellation = self::capture($failure, $next);

        if ($cancellation !== null) {
            throw self::preferCancellation($failure, $cancellation);
        }
    }

    /**
     * Select the kept failure like Coroutine::preferCancellation() and report the one it displaces.
     */
    public static function preferCancellation(?Throwable $kept, Throwable $next): Throwable
    {
        $selected = Coroutine::preferCancellation($kept, $next);
        $displaced = $selected === $next ? $kept : $next;

        if ($displaced !== null && $displaced !== $selected) {
            $reportingCancellation = self::reportDisplaced($displaced);

            if ($reportingCancellation !== null && ! Coroutine::causedByCancellation($selected)) {
                self::report($selected);

                return $reportingCancellation;
            }
        }

        return $selected;
    }

    /**
     * Report a displaced failure without throwing and return any cancellation raised by reporting.
     */
    private static function reportDisplaced(Throwable $exception): ?Throwable
    {
        // @phpstan-ignore hypervel.cancellation.exactType (a terminal reporter: a cleanup failure carrying cancellation is still reported)
        if ($exception instanceof CanceledException) {
            return null;
        }

        try {
            $container = Container::getInstance();

            if ($container->has(ExceptionHandler::class)) {
                $container->make(ExceptionHandler::class)->report($exception);

                return null;
            }
        } catch (Throwable $reportingFailure) {
            if (Coroutine::causedByCancellation($reportingFailure)
                && ! Coroutine::causedByCancellation($exception)
            ) {
                return $reportingFailure;
            }
        }

        self::log($exception);

        return null;
    }
}
