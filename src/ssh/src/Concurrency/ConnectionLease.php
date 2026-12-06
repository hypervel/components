<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Concurrency;

use Closure;
use Hypervel\Contracts\Limiters\Lease;
use Hypervel\Contracts\Limiters\RefreshableLease;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Channel;
use Hypervel\Ssh\Exceptions\ConcurrencyLimitException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_pop;
use function hrtime;
use function min;

class ConnectionLease
{
    protected bool $released = false;

    protected bool $lost = false;

    protected bool $refreshing = false;

    protected bool $refreshStopped = false;

    /**
     * @var Channel<bool>
     */
    protected ?Channel $refreshChannel = null;

    /**
     * @var Channel<bool>
     */
    protected ?Channel $refreshCompletion = null;

    /**
     * @param array<int, Lease> $leases
     */
    public function __construct(
        protected array $leases,
        protected ?float $expiresAt = null,
        protected ?int $ttl = null,
    ) {
    }

    /**
     * Keep ownership of the live resources on this instance.
     */
    private function __clone(): void
    {
    }

    /**
     * Create an empty governance lease.
     */
    public static function empty(): static
    {
        return new static([]);
    }

    /**
     * Determine if this aggregate holds any leases.
     */
    public function hasLeases(): bool
    {
        return $this->leases !== [];
    }

    /**
     * Stop and join lease refreshing without releasing the held leases.
     */
    public function stopRefreshing(): void
    {
        if ($this->refreshStopped) {
            return;
        }

        $this->refreshStopped = true;

        $refreshChannel = $this->refreshChannel;
        $refreshCompletion = $this->refreshCompletion;

        if ($refreshChannel !== null && $refreshCompletion !== null) {
            $refreshChannel->close();
            $cancellation = null;

            while (true) {
                try {
                    if ($refreshCompletion->pop() === false && $refreshCompletion->wasCanceled()) {
                        throw new CanceledException('Waiting for SSH lease refresh to stop was canceled.');
                    }

                    break;
                } catch (CanceledException $exception) {
                    $cancellation ??= $exception;
                }
            }

            if ($cancellation !== null) {
                throw $cancellation;
            }
        }
    }

    /**
     * Release every acquired limit lease.
     */
    public function release(): void
    {
        if ($this->released) {
            return;
        }

        $this->released = true;
        $firstException = null;

        try {
            $this->stopRefreshing();
        } catch (Throwable $exception) {
            $firstException = $exception;
        }

        while ($this->leases !== []) {
            $lease = array_pop($this->leases);

            try {
                $lease->release();
            } catch (Throwable $exception) {
                $firstException = Coroutine::preferCancellation($firstException, $exception);
            }
        }

        if ($firstException !== null) {
            throw $firstException;
        }
    }

    /**
     * Verify ownership if earlier waits used up the time this operation needs.
     */
    public function ensureRemaining(int $seconds): void
    {
        if (! $this->refreshing && $this->expiresAt !== null && hrtime(true) / 1e9 + $seconds >= $this->expiresAt) {
            $this->refresh();
        }

        $this->ensureActive();
    }

    /**
     * Refresh every held lease.
     */
    public function refresh(?int $seconds = null): bool
    {
        $ttl = $seconds ?? $this->ttl;
        $expiresAt = $ttl === null ? null : hrtime(true) / 1e9 + $ttl;

        foreach ($this->leases as $lease) {
            if (! $lease instanceof RefreshableLease || ! $lease->refresh($seconds)) {
                $this->lost = true;

                return false;
            }
        }

        $this->expiresAt = $expiresAt;

        return true;
    }

    /**
     * Get the soonest remaining finite lifetime across held leases.
     */
    public function getRemainingLifetime(): ?float
    {
        $remainingLifetime = null;

        foreach ($this->leases as $lease) {
            if (! $lease instanceof RefreshableLease) {
                continue;
            }

            $leaseLifetime = $lease->getRemainingLifetime();

            if ($leaseLifetime === null) {
                continue;
            }

            $remainingLifetime = $remainingLifetime === null
                ? $leaseLifetime
                : min($remainingLifetime, $leaseLifetime);
        }

        return $remainingLifetime;
    }

    /**
     * Start refreshing the held leases until release.
     *
     * @param null|Closure(): void $onLost
     */
    public function startRefreshing(int $interval, ?Closure $onLost = null): void
    {
        if (! $this->hasLeases() || $this->stopped() || $this->refreshing) {
            return;
        }

        $refreshChannel = new Channel(1);
        $refreshCompletion = new Channel(1);
        $this->refreshChannel = $refreshChannel;
        $this->refreshCompletion = $refreshCompletion;
        $this->refreshing = true;

        try {
            Coroutine::create(function () use ($interval, $onLost, $refreshChannel, $refreshCompletion): void {
                $refreshException = null;
                $notifyLost = false;

                try {
                    while (! $this->stopped()) {
                        $delay = $this->refreshDelay($interval);
                        if ($delay > 0) {
                            $refreshChannel->pop($delay);
                            if ($this->stopped() || ! $refreshChannel->timedOut()) {
                                return;
                            }
                        }

                        try {
                            if ($this->refresh()) {
                                continue;
                            }
                        } catch (Throwable $exception) {
                            $this->lost = true;
                            $refreshException = $exception;
                        }

                        $notifyLost = true;

                        break;
                    }

                    if ($notifyLost && $onLost !== null) {
                        try {
                            $onLost();
                        } catch (Throwable $exception) {
                            $refreshException = Coroutine::preferCancellation($refreshException, $exception);
                        }
                    }

                    if ($refreshException !== null) {
                        throw $refreshException;
                    }
                } finally {
                    // stopRefreshing() joins this callback, so onLost must not release its own aggregate.
                    $refreshCompletion->push(true);
                }
            });
        } catch (Throwable $exception) {
            $this->refreshing = false;
            $refreshChannel->close();
            $refreshCompletion->close();
            $this->refreshChannel = null;
            $this->refreshCompletion = null;

            throw $exception;
        }
    }

    /**
     * Measure the interval from acquisition or the start of the last owner-checked renewal.
     */
    protected function refreshDelay(int $interval): float
    {
        return $this->expiresAt === null || $this->ttl === null
            ? $interval
            : $this->expiresAt - $this->ttl + $interval - hrtime(true) / 1e9;
    }

    /**
     * Determine if the refresher should stop.
     *
     * @phpstan-impure
     */
    protected function stopped(): bool
    {
        return $this->released || $this->lost || $this->refreshStopped;
    }

    /**
     * Determine if any held lease has been lost.
     */
    public function lost(): bool
    {
        return $this->lost;
    }

    /**
     * Throw if the governance lease is no longer owned.
     */
    public function ensureActive(): void
    {
        if ($this->lost || ($this->expiresAt !== null && hrtime(true) / 1e9 >= $this->expiresAt)) {
            throw new ConcurrencyLimitException('The SSH governance lease was lost before the operation could continue.');
        }
    }
}
