<?php

declare(strict_types=1);

namespace Hypervel\Coroutine;

use Closure;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Coroutine\Exceptions\ChildTerminationTimeoutException;
use Hypervel\Coroutine\Exceptions\ExceptionThrower;
use Hypervel\Coroutine\Exceptions\WaitTimeoutException;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function hrtime;
use function is_array;
use function sprintf;

class Waiter
{
    /**
     * The default time a canceled child gets to unwind and run its deferred cleanup.
     */
    public const float DEFAULT_CLEANUP_TIMEOUT_SECONDS = 10.0;

    protected const float DEFAULT_TIMEOUT_SECONDS = 10.0;

    protected float $cleanupTimeout = self::DEFAULT_CLEANUP_TIMEOUT_SECONDS;

    public function __construct(
        protected float $timeout = self::DEFAULT_TIMEOUT_SECONDS,
    ) {
    }

    /**
     * Execute a closure in a coroutine and wait for the result.
     *
     * @template TReturn
     * @param Closure():TReturn $closure
     * @param null|float $timeout Timeout in seconds (null uses default)
     * @param array<array-key>|bool $copyContext When set, parent coroutine context is copied to the child.
     *                                           false = fresh context (default), true or empty array = copy all keys, non-empty array = copy listed keys only.
     *                                           Objects stored directly in context are shared by reference by default. Values implementing
     *                                           Hypervel\Context\ReplicableContext are copied via replicate(), while values implementing
     *                                           Hypervel\Context\NonCopyableContext are omitted.
     * @param bool $waitForChildTermination Wait without a limit for a canceled child to terminate: after the cleanup allowance on timeout, and before the waiting coroutine's own cancellation propagates
     * @return TReturn
     * @throws CanceledException When the waiting coroutine is canceled
     * @throws WaitTimeoutException When the wait times out
     * @throws ChildTerminationTimeoutException When a canceled child outlives the cleanup allowance in strict mode
     */
    public function wait(
        Closure $closure,
        ?float $timeout = null,
        bool|array $copyContext = false,
        bool $waitForChildTermination = false,
    ): mixed {
        $timeout ??= $this->timeout;

        $result = null;
        $childCoroutineId = null;
        $childCancellationRequested = false;
        $callable = static function () use ($closure, &$result): void {
            try {
                $result = $closure();
            } catch (Throwable $exception) {
                $result = new ExceptionThrower($exception);
            }
        };
        $wrapper = static function (Closure $run) use (&$childCoroutineId, &$result): void {
            // The parent can be canceled while the child is still starting, before the ID is returned.
            $childCoroutineId = Coroutine::id();

            try {
                $run();
            } catch (Throwable $exception) {
                // The child failed or was canceled during startup, before the closure could run.
                $result = new ExceptionThrower($exception);
            }
        };

        // Creating a coroutine runs the child synchronously until its first yield.
        $deadline = $timeout > 0 ? hrtime(true) / 1e9 + $timeout : null;
        try {
            $childCoroutineId = $copyContext === false
                ? Coroutine::createOwned($callable, $wrapper)
                : Coroutine::forkOwned($callable, $wrapper, is_array($copyContext) ? $copyContext : []);
        } catch (CanceledException $exception) {
            $this->cancelChild($childCoroutineId, $childCancellationRequested, $waitForChildTermination);
            throw $exception;
        }

        // A child that never waited has already ended. A join returns after its deferred work.
        if (Coroutine::exists($childCoroutineId)) {
            try {
                $remaining = $deadline === null ? $timeout : $deadline - hrtime(true) / 1e9;
                $joined = ($deadline === null || $remaining > 0) && Coroutine::join([$childCoroutineId], $remaining);
            } catch (CanceledException $exception) {
                $this->cancelChild($childCoroutineId, $childCancellationRequested, $waitForChildTermination);
                throw $exception;
            }

            if (! $joined && Coroutine::exists($childCoroutineId)) {
                try {
                    // Throw into the operation so an interrupted wait cannot be ignored accidentally,
                    // then give the child a bounded interval to unwind and run deferred cleanup.
                    $this->cancelChild($childCoroutineId, $childCancellationRequested);
                    Coroutine::join([$childCoroutineId], $this->cleanupTimeout);
                } catch (CanceledException $exception) {
                    $this->cancelChild($childCoroutineId, $childCancellationRequested, $waitForChildTermination);
                    throw $exception;
                }

                // A false join may mean either timeout or a missing coroutine, so only
                // existence proves that the child survived the cleanup allowance.
                if ($waitForChildTermination && Coroutine::exists($childCoroutineId)) {
                    $cancellation = $this->awaitChildTermination($childCoroutineId);

                    if ($cancellation !== null) {
                        throw $cancellation;
                    }

                    // The wait already timed out, so discard any result produced during the extended unwind.
                    throw new ChildTerminationTimeoutException(sprintf(
                        'Wait failed, reason: Timed out for %s s and child coroutine did not terminate within %s s',
                        $timeout,
                        $this->cleanupTimeout,
                    ));
                }

                throw new WaitTimeoutException(sprintf('Wait failed, reason: Timed out for %s s', $timeout));
            }
        }

        if ($result instanceof ExceptionThrower) {
            $exception = $result->getThrowable();

            if (Coroutine::causedByCancellation($exception)) {
                throw new ChildCancellationException(
                    'A child coroutine managed by Waiter was canceled while its owner remained active.',
                    previous: $exception,
                );
            }

            throw $exception;
        }

        // @phpstan-ignore return.type (a child that finished set the result)
        return $result;
    }

    /**
     * Cancel the owned child once when it is still active, and wait for it to terminate when required.
     */
    protected function cancelChild(?int $childCoroutineId, bool &$cancellationRequested, bool $waitForTermination = false): void
    {
        if ($childCoroutineId === null) {
            return;
        }

        if (! $cancellationRequested && Coroutine::exists($childCoroutineId)) {
            $cancellationRequested = true;
            EngineCoroutine::cancelById($childCoroutineId, throwException: true);
        }

        if ($waitForTermination) {
            $this->awaitChildTermination($childCoroutineId);
        }
    }

    /**
     * Wait until the child has terminated, however often the waiting coroutine is canceled meanwhile.
     *
     * @return null|CanceledException the waiting coroutine's first cancellation during the wait
     */
    protected function awaitChildTermination(int $childCoroutineId): ?CanceledException
    {
        try {
            Coroutine::joinUninterruptibly([$childCoroutineId]);
        } catch (CanceledException $exception) {
            return $exception;
        }

        return null;
    }
}
