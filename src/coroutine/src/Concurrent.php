<?php

declare(strict_types=1);

namespace Hypervel\Coroutine;

use Closure;
use Hypervel\Coroutine\Exceptions\ChannelClosedException;
use Hypervel\Coroutine\Exceptions\InvalidArgumentException;
use Hypervel\Engine\Channel;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function in_array;
use function sprintf;

/**
 * @method bool isFull()
 * @method bool isEmpty()
 */
class Concurrent
{
    /**
     * @var Channel<true>
     */
    protected Channel $channel;

    /**
     * @throws InvalidArgumentException
     */
    public function __construct(
        protected int $limit,
    ) {
        if ($limit < 1) {
            // Swoole would turn this into a limit of one.
            throw new InvalidArgumentException("The concurrency limit must be at least 1, {$limit} given.");
        }

        $this->channel = new Channel($limit);
    }

    /**
     * Proxy isFull() and isEmpty() to the channel.
     *
     * @param array<array-key, mixed> $arguments
     *
     * @throws InvalidArgumentException When method is not supported
     */
    public function __call(string $name, array $arguments): bool
    {
        if (in_array($name, ['isFull', 'isEmpty'], true)) {
            return $this->channel->{$name}(...$arguments);
        }

        throw new InvalidArgumentException(sprintf('The method %s is not supported.', $name));
    }

    /**
     * Get the concurrency limit.
     */
    public function getLimit(): int
    {
        return $this->limit;
    }

    /**
     * Get the current number of running coroutines.
     */
    public function getRunningCoroutineCount(): int
    {
        return $this->channel->length();
    }

    /**
     * Wait until a concurrency slot becomes available.
     *
     * The observed slot is released before this method returns. Another
     * producer may claim it first, in which case create() will wait normally.
     */
    public function waitForAvailableSlot(float $timeout = -1): bool
    {
        if (! $this->channel->push(true, $timeout)) {
            if ($this->channel->wasCanceled()) {
                throw new CanceledException('Waiting for a concurrency slot was canceled.');
            }

            if ($this->channel->isClosed()) {
                throw new ChannelClosedException('The concurrency channel is closed.');
            }

            return false;
        }

        // The successful push guarantees this token remains available, so an
        // unbounded pop cannot block and cannot strand capacity after a timeout.
        $this->channel->pop();

        return true;
    }

    /**
     * Create a new coroutine with concurrency limiting.
     */
    public function create(callable $callable): void
    {
        $this->start($callable);
    }

    /**
     * Create a new coroutine with concurrency limiting and parent context propagation.
     *
     * @param array<array-key> $keys Context keys to copy (empty = all keys)
     */
    public function fork(callable $callable, array $keys = []): void
    {
        $this->start($callable, $keys);
    }

    /**
     * Start a coroutine that owns one concurrency slot.
     *
     * The optional wrapper runs at native child entry and must invoke the supplied
     * runner exactly once. Outside the runner it must not wait for I/O or other work.
     * Finalize ownership before notifying waiters, which may run immediately.
     *
     * @param array<array-key>|false $copyContext
     * @param null|Closure(Closure(): void): void $wrapper
     */
    protected function start(callable $callable, array|false $copyContext = false, ?Closure $wrapper = null): void
    {
        $this->acquireSlot();
        $started = false;
        $slotWrapper = function (Closure $run) use (&$started, $wrapper): void {
            try {
                $started = true;

                if ($wrapper === null) {
                    $run();
                } else {
                    $wrapper($run);
                }
            } finally {
                $this->channel->pop();
            }
        };

        try {
            if ($copyContext === false) {
                Coroutine::createOwned($callable, $slotWrapper);
            } else {
                Coroutine::forkOwned($callable, $slotWrapper, $copyContext);
            }
        } catch (Throwable $exception) {
            if (! $started) {
                $this->channel->pop();
            }

            throw $exception;
        }
    }

    /**
     * Acquire one concurrency slot.
     */
    protected function acquireSlot(): void
    {
        if ($this->channel->push(true)) {
            return;
        }

        if ($this->channel->wasCanceled()) {
            throw new CanceledException('Waiting for a concurrency slot was canceled.');
        }

        throw new ChannelClosedException('The concurrency channel is closed.');
    }
}
