<?php

declare(strict_types=1);

namespace Hypervel\Coroutine;

use Closure;
use Google\Cloud\Core\Exception\ServiceException;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Hypervel\Coroutine\Exceptions\ForeignCancellationException;
use Hypervel\Engine\Coroutine as Co;
use Hypervel\Engine\Exceptions\CoroutineDestroyedException;
use Hypervel\Engine\Exceptions\RunningInNonCoroutineException;
use Hypervel\Support\Attributes\BootOnly;
use Swoole\Coroutine as SwooleCoroutine;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_any;
use function array_flip;
use function array_key_exists;
use function array_keys;
use function count;
use function error_log;
use function hrtime;
use function intval;
use function swoole_last_error;
use function usleep;

class Coroutine
{
    public const string DETACHED_CONTEXT_KEY = '__coroutine.detached';

    /** @internal */
    public const string DATABASE_DEFAULT_CONNECTION_CONTEXT_KEY = '__database.default_connection';

    protected static bool $reportExceptions = true;

    /**
     * @var array<callable>
     */
    protected static array $afterCreatedCallbacks = [];

    /**
     * Returns the current coroutine ID.
     *
     * Returns -1 when running in non-coroutine context.
     */
    public static function id(): int
    {
        return SwooleCoroutine::getCid();
    }

    /**
     * Register a callback to be called after a coroutine is created.
     *
     * The callback persists in a static property for the worker lifetime and
     * runs for every subsequently created coroutine. Callbacks run
     * synchronously during child startup and must not suspend. Hooks that
     * inherit parent context must honor DETACHED_CONTEXT_KEY while preserving
     * values explicitly installed in the child.
     */
    #[BootOnly]
    public static function afterCreated(callable $callback): void
    {
        static::$afterCreatedCallbacks[] = $callback;
    }

    /**
     * Register a callback to be executed when the coroutine exits.
     */
    public static function defer(callable $callable): void
    {
        Co::defer(static function () use ($callable) {
            try {
                $callable();
            } catch (Throwable $throwable) {
                static::reportUncaught($throwable);
            }
        });
    }

    /**
     * Sleep for the given number of seconds.
     */
    public static function sleep(float $seconds): void
    {
        // @phpstan-ignore hypervel.rawSleep (the coroutine sleep itself: hooked usleep() yields the coroutine)
        usleep(intval($seconds * 1000 * 1000));
    }

    /**
     * Returns the parent coroutine ID.
     *
     * Returns 0 when running in the top level coroutine.
     *
     * @throws RunningInNonCoroutineException When running in non-coroutine context
     * @throws CoroutineDestroyedException When the coroutine has been destroyed
     */
    public static function parentId(?int $coroutineId = null): int
    {
        return Co::pid($coroutineId);
    }

    /**
     * Create a new coroutine.
     */
    public static function create(callable $callable, bool $detached = false): int
    {
        return self::createWithContext($callable, $detached ? [self::DETACHED_CONTEXT_KEY => true] : [], null);
    }

    /**
     * Create a coroutine whose lifecycle is owned by a wrapper.
     *
     * The wrapper runs at native child entry and must invoke the supplied runner
     * exactly once. Outside the runner it must not wait for I/O or other work.
     * Finalize ownership before notifying waiters, which may run immediately.
     * Detachment prevents implicit parent-context propagation during startup.
     *
     * @param Closure(Closure(): void): void $wrapper
     */
    public static function createOwned(callable $callable, Closure $wrapper, bool $detached = false): int
    {
        return self::createWithContext($callable, $detached ? [self::DETACHED_CONTEXT_KEY => true] : [], $wrapper);
    }

    /**
     * Create a coroutine with a copy of the parent coroutine context.
     *
     * @param array<array-key> $keys Context keys to copy (empty = all keys)
     */
    public static function fork(callable $callable, array $keys = []): int
    {
        $context = CoroutineContext::captureFrom($keys);

        // Forks created by startup hooks must not inherit the parent's detachment instruction.
        unset($context[self::DETACHED_CONTEXT_KEY]);

        return self::createWithContext($callable, $context, null);
    }

    /**
     * Create an owned coroutine with a copy of the parent coroutine context.
     *
     * The wrapper runs at native child entry and must invoke the supplied runner
     * exactly once. Outside the runner it must not wait for I/O or other work.
     * Finalize ownership before notifying waiters, which may run immediately.
     * Detachment prevents parent fallback without discarding the copied context.
     *
     * @param Closure(Closure(): void): void $wrapper
     * @param array<array-key> $keys Context keys to copy (empty = all keys)
     */
    public static function forkOwned(callable $callable, Closure $wrapper, array $keys = [], bool $detached = false): int
    {
        $context = CoroutineContext::captureFrom($keys);
        unset($context[self::DETACHED_CONTEXT_KEY]);

        if ($detached) {
            $context[self::DETACHED_CONTEXT_KEY] = true;
        }

        return self::createWithContext($callable, $context, $wrapper);
    }

    /**
     * Create a coroutine after installing its initial context.
     *
     * @param array<array-key, mixed> $context
     */
    private static function createWithContext(callable $callable, array $context, ?Closure $wrapper): int
    {
        // Standalone database managers have no service provider to register a startup hook.
        if (! isset($context[self::DETACHED_CONTEXT_KEY]) && ! array_key_exists(self::DATABASE_DEFAULT_CONNECTION_CONTEXT_KEY, $context)) {
            $defaults = SwooleCoroutine::getContext()[self::DATABASE_DEFAULT_CONNECTION_CONTEXT_KEY] ?? null;
            if ($defaults !== null) {
                $context[self::DATABASE_DEFAULT_CONNECTION_CONTEXT_KEY] = $defaults;
            }
        }

        // @phpstan-ignore hypervel.rawCoroutine (the framework wrapper: its callback catches and reports every exception)
        $coroutine = Co::create(static function () use ($callable, $context, $wrapper): void {
            try {
                if ($wrapper === null) {
                    self::runChild($callable, $context);

                    return;
                }

                $wrapper(static function () use ($callable, $context): void {
                    self::runChild($callable, $context);
                });
            } catch (Throwable $throwable) {
                static::reportUncaught($throwable);
            }
        });

        return $coroutine->getId();
    }

    /**
     * Install startup context and run a child callable.
     *
     * @param array<array-key, mixed> $context
     */
    private static function runChild(callable $callable, array $context): void
    {
        CoroutineContext::setMany($context);

        foreach (static::$afterCreatedCallbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $throwable) {
                static::printLog($throwable);
            }
        }

        // Detachment affects startup inheritance, not the child's own descendants.
        if (isset($context[self::DETACHED_CONTEXT_KEY])) {
            CoroutineContext::forget(self::DETACHED_CONTEXT_KEY);
        }

        $callable();
    }

    /**
     * Wait for the given coroutines to finish.
     *
     * A false return may mean that no supplied coroutine remained active or
     * that the timeout elapsed. It is not a general failure signal.
     *
     * @param list<int> $coroutineIds
     * @throws CanceledException if the caller is canceled during the wait
     */
    public static function join(array $coroutineIds, float $timeout = -1): bool
    {
        $joined = Co::join($coroutineIds, $timeout);

        // Swoole rejects repeated live IDs before waiting. Retry only that case to avoid copying normal lists.
        if (! $joined && swoole_last_error() === SWOOLE_ERROR_WRONG_OPERATION && count($coroutineIds) > 1) {
            $distinctIds = array_keys(array_flip($coroutineIds));
            if (count($distinctIds) < count($coroutineIds)) {
                $joined = Co::join($distinctIds, $timeout);
            }
        }

        // A join with no live targets doesn't yield, so isCanceled() can still describe an earlier wait.
        if (! $joined && swoole_last_error() === SWOOLE_ERROR_CO_CANCELED) {
            throw new CanceledException('Waiting for child coroutines was canceled.');
        }

        return $joined;
    }

    /**
     * Wait for the given coroutines to finish before propagating caller cancellation.
     *
     * A timeout of zero or less waits without limit, like join().
     *
     * @param list<int> $coroutineIds
     * @return bool whether none of the supplied coroutines remain active
     * @throws CanceledException if the caller was canceled during the wait
     */
    public static function joinUninterruptibly(array $coroutineIds, float $timeout = -1): bool
    {
        $deadline = $timeout > 0 ? hrtime(true) / 1e9 + $timeout : null;
        $cancellation = null;
        $joined = false;

        do {
            try {
                $joined = static::join($coroutineIds, $timeout);
                break;
            } catch (CanceledException $exception) {
                $cancellation ??= $exception;
            }
        } while ($deadline === null || ($timeout = $deadline - hrtime(true) / 1e9) > 0);

        if ($cancellation !== null) {
            throw $cancellation;
        }

        return $joined || ! array_any($coroutineIds, Co::exists(...));
    }

    /**
     * Determine if currently running in a coroutine.
     */
    public static function inCoroutine(): bool
    {
        return SwooleCoroutine::getCid() > 0;
    }

    /**
     * Get coroutine statistics.
     *
     * @return array<string, int>
     */
    public static function stats(): array
    {
        return Co::stats();
    }

    /**
     * Determine if a coroutine with the given ID exists.
     *
     * @phpstan-impure The coroutine may finish between calls.
     */
    public static function exists(int $id): bool
    {
        return Co::exists($id);
    }

    /**
     * Get a list of all coroutine IDs.
     *
     * @return iterable<int>
     */
    public static function list(): iterable
    {
        return Co::list();
    }

    /**
     * Determine if the given exception was caused by cancellation, including errors raised during cleanup.
     */
    public static function causedByCancellation(Throwable $exception): bool
    {
        do {
            if ($exception instanceof ForeignCancellationException) {
                return false;
            }

            // @phpstan-ignore hypervel.cancellation.exactType (the classification primitive walking the chain)
            if ($exception instanceof CanceledException) {
                return true;
            }

            // Google's service cause is separate from the exception PHP chains during cleanup.
            if ($exception instanceof ServiceException
                && ($cause = $exception->getServiceException()) !== null
                && static::causedByCancellation($cause)) {
                return true;
            }

            $exception = $exception->getPrevious();
        } while ($exception !== null);

        return false;
    }

    /**
     * Keep the first failure unless a later failure carries this coroutine's cancellation.
     */
    public static function preferCancellation(?Throwable $kept, Throwable $next): Throwable
    {
        return $kept === null || (static::causedByCancellation($next) && ! static::causedByCancellation($kept))
            ? $next
            : $kept;
    }

    /**
     * Enable or disable exception reporting in coroutines.
     *
     * The flag persists in a static property for the worker lifetime and
     * applies to every coroutine spawned across the process.
     */
    #[BootOnly]
    public static function reportExceptions(bool $report = true): void
    {
        static::$reportExceptions = $report;
    }

    /**
     * Report an exception through the exception handler.
     *
     * @throws Throwable When cancellation or its cleanup failure must propagate
     */
    protected static function printLog(Throwable $throwable): void
    {
        // @phpstan-ignore hypervel.cancellation.exactType (a terminal reporter: a cleanup failure carrying cancellation is still reported)
        if ($throwable instanceof CanceledException) {
            throw $throwable;
        }

        if (! static::$reportExceptions) {
            return;
        }

        try {
            $container = Container::getInstance();

            if ($container->has(ExceptionHandlerContract::class)) {
                $container->make(ExceptionHandlerContract::class)
                    ->report($throwable);
            }
        } catch (Throwable $exception) {
            if (static::causedByCancellation($exception)) {
                throw $exception;
            }

            try {
                error_log((string) $throwable);
            } catch (Throwable $exception) {
                if (static::causedByCancellation($exception)) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * Report an exception without allowing cancellation to escape a terminal coroutine boundary.
     */
    protected static function reportUncaught(Throwable $throwable): void
    {
        // @phpstan-ignore hypervel.cancellation.exactType (a terminal boundary: a cleanup failure carrying cancellation is still reported)
        if ($throwable instanceof CanceledException) {
            return;
        }

        try {
            static::printLog($throwable);
        } catch (Throwable $exception) {
            if (! static::causedByCancellation($exception)) {
                throw $exception;
            }
        }
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$reportExceptions = true;
        static::$afterCreatedCallbacks = [];
    }
}
