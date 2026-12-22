<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Support;

use Closure;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Ssh\Exceptions\TimeoutException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function hrtime;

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

        ConnectionResolver::releaseIdleConnections();

        if (hrtime(true) / 1_000_000_000 >= $deadline) {
            throw new TimeoutException("The SSH {$description} timed out after {$timeout} seconds.");
        }

        $result = new Channel(1);
        $started = Coroutine::createOwned(
            static function () use ($result, $operation, $deadline): void {
                // Startup reporting can consume cancellation before a command is sent.
                if (! $result->isClosed() && hrtime(true) / 1_000_000_000 < $deadline) {
                    $result->push($operation());
                }
            },
            static function (Closure $run) use ($result): void {
                try {
                    $run();
                } catch (Throwable $exception) {
                    $result->push(new FailedDeadlineOperation($exception));
                }
            },
        );

        // Creation runs the child until its first yield. A queued result is ready
        // even if the budget is spent, but popping an empty channel with zero waits forever.
        $remaining = $deadline - hrtime(true) / 1_000_000_000;
        $expired = $remaining <= 0 && $result->isEmpty();

        try {
            $value = $expired ? false : $result->pop($remaining);

            if (! $expired && $value === false && $result->wasCanceled()) {
                throw new CanceledException('The SSH deadline wait was canceled.');
            }
        } catch (Throwable $exception) {
            $result->close();

            try {
                $this->cancelAndJoin($started);
            } catch (Throwable) {
                // Preserve the original wait failure over a secondary cleanup failure.
            }

            throw $exception;
        }

        if ($expired || ($value === false && $result->timedOut())) {
            $result->close();
            $this->cancelAndJoin($started);

            throw new TimeoutException("The SSH {$description} timed out after {$timeout} seconds.");
        }

        Coroutine::joinUninterruptibly([$started]);

        if ($value instanceof FailedDeadlineOperation) {
            $failure = $value->throwable();
            if (Coroutine::causedByCancellation($failure)) {
                throw new ChildCancellationException("The SSH {$description} was canceled.", previous: $failure);
            }

            throw $failure;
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
