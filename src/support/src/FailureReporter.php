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
 * Reports secondary failures at boundaries that must keep the failure they are already handling.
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
     * Select the kept failure like Coroutine::preferCancellation() and report the one it displaces.
     */
    public static function preferCancellation(?Throwable $kept, Throwable $next): Throwable
    {
        $selected = Coroutine::preferCancellation($kept, $next);
        $displaced = $selected === $next ? $kept : $next;

        if ($displaced !== null && $displaced !== $selected) {
            $reportingCancellation = self::reportDisplaced($displaced);

            if ($reportingCancellation !== null && ! Coroutine::causedByCancellation($selected)) {
                self::log($selected);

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
            if (Coroutine::causedByCancellation($reportingFailure)) {
                return $reportingFailure;
            }
        }

        self::log($exception);

        return null;
    }
}
