<?php

declare(strict_types=1);

namespace Hypervel\Container;

use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Contracts\Container\CircularDependencyException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ForeignCancellationException;
use Swoole\Coroutine as SwooleCoroutine;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use Throwable;

/**
 * Coordinates one cacheable first resolution across coroutines.
 *
 * @internal
 */
class SharedResolution
{
    /**
     * The coroutines waiting for each owner, across all containers.
     *
     * @var array<int, array<int, true>>
     */
    private static array $waits = [];

    protected ?Channel $signal = null;

    protected bool $settled = false;

    protected mixed $value = null;

    protected ?Throwable $failure = null;

    public function __construct(
        public readonly int $ownerId,
        public readonly bool $sharesResult = true,
    ) {
    }

    /**
     * Publish the completed resolution and wake every waiter.
     */
    public function complete(mixed $value): void
    {
        $this->value = $value;
        $this->settled = true;
        $this->signal?->close();
    }

    /**
     * Publish the resolution failure and wake every waiter.
     */
    public function fail(Throwable $failure): void
    {
        // The owner's cancellation belongs to the owner. Waiters see an ordinary
        // failure, so their own requests and jobs do not stop as if canceled.
        $this->failure = Coroutine::causedByCancellation($failure)
            ? new BindingResolutionException('Shared container resolution was canceled before completion.', previous: new ForeignCancellationException(
                'The coroutine resolving the shared service was canceled.',
                previous: $failure,
            ))
            : $failure;
        $this->settled = true;
        $this->signal?->close();
    }

    /**
     * Wait for and return the completed resolution.
     *
     * @throws BindingResolutionException
     * @throws CanceledException
     * @throws Throwable
     */
    public function await(?string $abstract = null): mixed
    {
        if (! $this->settled) {
            $waiter = Coroutine::id();
            if ($this->ownerId <= 0 || $waiter <= 0) {
                throw new BindingResolutionException('Cannot wait for shared work when its owner or waiter is outside a coroutine.');
            }

            if ($this->wouldDeadlock($waiter)) {
                $exception = new CircularDependencyException('Circular dependency detected while waiting for shared work.');
                if ($abstract !== null) {
                    $exception->addDefinitionName($abstract);
                }
                throw $exception;
            }

            self::$waits[$this->ownerId][$waiter] = true;
            try {
                ($this->signal ??= new Channel(1))->pop();
            } finally {
                unset(self::$waits[$this->ownerId][$waiter]);
                if (empty(self::$waits[$this->ownerId])) {
                    unset(self::$waits[$this->ownerId]);
                }
            }
        }

        // The owner always settles before waking waiters, so an unsettled wake is this waiter's cancellation.
        if (! $this->settled) {
            throw new CanceledException('Waiting for a shared container resolution was canceled.');
        }

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->value;
    }

    /**
     * Determine whether waiting on the owner would block an ancestor or close a wait cycle.
     */
    private function wouldDeadlock(int $waiter): bool
    {
        $pending = [$waiter];
        $seen = [];

        while ($pending !== []) {
            $current = array_pop($pending);

            // A parent can be waiting for its child outside the container.
            while ($current !== false && $current > 0 && ! isset($seen[$current])) {
                if ($current === $this->ownerId) {
                    return true;
                }

                $seen[$current] = true;
                foreach (self::$waits[$current] ?? [] as $blocked => $_) {
                    if (! isset($seen[$blocked])) {
                        $pending[] = $blocked;
                    }
                }

                $current = SwooleCoroutine::getPcid($current);
            }
        }

        return false;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        self::$waits = [];
    }
}
