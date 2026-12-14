<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Support;

use Closure;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Ssh\Exceptions\TimeoutException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function hrtime;
use function Hypervel\Coroutine\go;

class Deadline
{
    protected float $cleanupTimeout = 10.0;

    /**
     * Run an operation with a coroutine deadline.
     *
     * @template TReturn
     * @param Closure(): TReturn $operation
     * @return TReturn
     */
    public function run(Closure $operation, int|float|null $timeout, string $description): mixed
    {
        if ($timeout === null || $timeout <= 0) {
            // The operation waits on the SSH server in this coroutine.
            ConnectionResolver::releaseIdleConnections();

            return $operation();
        }

        $deadline = hrtime(true) / 1_000_000_000 + $timeout;

        // Releasing can suspend, so the wait is measured afterwards against the same deadline.
        ConnectionResolver::releaseIdleConnections();
        $remaining = $deadline - hrtime(true) / 1_000_000_000;

        if ($remaining <= 0) {
            throw new TimeoutException("The SSH {$description} timed out after {$timeout} seconds.");
        }

        $result = new Channel(1);
        $started = go(function () use ($operation, $result): void {
            try {
                $result->push($operation(), 0.0);
            } catch (Throwable $exception) {
                $result->push(new FailedDeadlineOperation($exception), 0.0);
            }
        });

        try {
            $value = $result->pop($remaining);

            if ($value === false && $result->wasCanceled()) {
                throw new CanceledException('The SSH deadline wait was canceled.');
            }
        } catch (Throwable $exception) {
            try {
                $this->cancelAndJoin($started);
            } catch (Throwable) {
                // Preserve the original wait failure over a secondary cleanup failure.
            }

            throw $exception;
        }

        if ($value === false && $result->timedOut()) {
            $this->cancelAndJoin($started);

            throw new TimeoutException("The SSH {$description} timed out after {$timeout} seconds.");
        }

        Coroutine::joinUninterruptibly([$started]);

        if ($value instanceof FailedDeadlineOperation) {
            throw $value->throwable();
        }

        return $value;
    }

    /**
     * Cancel a child operation and wait within the cleanup budget.
     */
    protected function cancelAndJoin(int $coroutineId): void
    {
        EngineCoroutine::cancelById($coroutineId, throwException: true);

        // Match the framework Waiter's cleanup ceiling without turning a timeout into an unbounded wait.
        Coroutine::joinUninterruptibly([$coroutineId], $this->cleanupTimeout);
    }
}
