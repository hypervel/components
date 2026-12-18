<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Closure;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Throwable;
use WeakMap;

use function count;
use function Hypervel\Coroutine\run;
use function register_shutdown_function;

/**
 * Release resources whose destructors perform coroutine-only I/O.
 *
 * @internal
 */
final class CoroutineCleanup
{
    /** @var null|WeakMap<object, Closure|true> */
    private static ?WeakMap $resources = null;

    /**
     * Track a resource without keeping it alive.
     *
     * Omit the callback for a wrapper whose children already own cleanup.
     *
     * @template T of object
     * @param T $resource
     * @param null|Closure(T): void $close
     */
    public static function register(object $resource, ?Closure $close = null): void
    {
        if (self::$resources === null) {
            self::$resources = new WeakMap;
            register_shutdown_function(self::flushState(...));
        }

        self::$resources[$resource] = $close ?? true;
    }

    /**
     * Determine whether releasing the last reference requires a coroutine.
     */
    public static function isRegistered(object $resource): bool
    {
        return isset(self::$resources[$resource]);
    }

    /**
     * Run cleanup in a coroutine and propagate failures back to the caller.
     */
    public static function run(Closure $cleanup): void
    {
        if (Coroutine::inCoroutine()) {
            $cleanup();

            return;
        }

        // An exception escaping Swoole's root coroutine terminates the process.
        $failure = null;
        run(static function () use ($cleanup, &$failure): void {
            try {
                $cleanup();
            } catch (Throwable $exception) {
                $failure = $exception;
            }
        }, swoole_hook_flags());

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Disconnect live resources before forking, keeping them tracked for reuse.
     *
     * During normal operation these connections may be in use by other coroutines.
     */
    #[BootOrTestsOnly]
    public static function closeAll(): void
    {
        self::closeResources(logFailures: false);
    }

    /**
     * Close every resource, logging failures directly when the application is shutting down.
     */
    private static function closeResources(bool $logFailures): void
    {
        $resources = self::$resources;

        if ($resources === null || count($resources) === 0) {
            return;
        }

        self::run(static function () use ($resources, $logFailures): void {
            $failure = null;

            foreach ($resources as $resource => $close) {
                if ($close === true) {
                    continue;
                }

                try {
                    $close($resource);
                } catch (Throwable $exception) {
                    if ($logFailures) {
                        FailureReporter::log($exception);
                    } else {
                        $failure = FailureReporter::preferCancellation($failure, $exception);
                    }
                }
            }

            if ($failure !== null) {
                throw $failure;
            }
        });
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        if (self::$resources === null) {
            return;
        }

        try {
            self::closeResources(logFailures: true);
        } catch (Throwable $exception) {
            FailureReporter::log($exception);
        } finally {
            // Keep the single process shutdown hook across test resets.
            self::$resources = new WeakMap;
        }
    }
}
