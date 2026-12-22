<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Concurrency;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Exceptions\SshException;
use Swoole\Coroutine\CanceledException;
use Throwable;

class AsyncOperation
{
    /**
     * @var Channel<CommandResult|Throwable>
     */
    protected Channel $channel;

    protected bool $cancelled = false;

    protected ?int $coroutineId = null;

    public function __construct(
        protected string $id,
        protected ?string $group = null,
    ) {
        $this->channel = new Channel(1);
    }

    /**
     * Keep ownership of the live resources on this instance.
     */
    private function __clone(): void
    {
    }

    /**
     * Get the operation id.
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Get the operation group.
     */
    public function group(): ?string
    {
        return $this->group;
    }

    /**
     * Wait for the operation result.
     */
    public function wait(): CommandResult
    {
        $releaseFailure = null;
        if ($this->channel->isEmpty()
            || ($this->coroutineId !== null && EngineCoroutine::exists($this->coroutineId))) {
            try {
                // The operation is still running on the server, or its owner is still cleaning up.
                ConnectionResolver::releaseIdleConnections();
            } catch (Throwable $exception) {
                // Leave a running operation for a later wait. A queued outcome still needs its owner's teardown.
                if ($this->channel->isEmpty()) {
                    throw $exception;
                }

                $releaseFailure = $exception;
            }
        }

        $outcome = $this->channel->pop();

        if ($outcome === false) {
            throw new CanceledException('Waiting for the SSH operation was canceled.');
        }

        try {
            if ($this->coroutineId !== null) {
                // Only the waiter holding the outcome joins the owner's deferred cleanup.
                Coroutine::joinUninterruptibly([$this->coroutineId]);
            }
        } catch (CanceledException $exception) {
            throw Coroutine::preferCancellation($releaseFailure, $exception);
        } finally {
            // Later and concurrent waits receive the same outcome after teardown.
            $this->channel->push($outcome);
        }

        if ($releaseFailure !== null) {
            throw $releaseFailure;
        }

        if ($outcome instanceof Throwable) {
            throw $outcome;
        }

        return $outcome;
    }

    /**
     * Cancel the operation.
     */
    public function cancel(): void
    {
        if ($this->cancelled) {
            return;
        }

        $this->cancelled = true;

        if ($this->coroutineId !== null && EngineCoroutine::exists($this->coroutineId)) {
            EngineCoroutine::cancelById($this->coroutineId, throwException: true);
        }
    }

    /**
     * Mark the coroutine that owns the live SSH operation.
     */
    public function runInCoroutine(int $coroutineId): static
    {
        $this->coroutineId = $coroutineId;

        return $this;
    }

    /**
     * Determine if the operation was cancelled.
     *
     * @phpstan-impure
     */
    public function cancelled(): bool
    {
        return $this->cancelled;
    }

    /**
     * Publish a successful operation result.
     */
    public function succeed(CommandResult $result): void
    {
        $this->channel->push($result);
    }

    /**
     * Publish a failed operation result.
     */
    public function fail(Throwable $exception): void
    {
        if (Coroutine::causedByCancellation($exception)) {
            $exception = new ChildCancellationException("The SSH operation [{$this->id}] was canceled.", previous: $exception);
        }

        $this->channel->push($exception);
    }

    /**
     * Prevent live SSH async operations from being serialized.
     */
    public function __serialize(): array
    {
        throw new SshException('Live SSH async operations cannot be serialized.');
    }
}
