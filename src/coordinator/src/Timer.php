<?php

declare(strict_types=1);

namespace Hypervel\Coordinator;

use Closure;
use Hypervel\Coroutine\Coroutine as FrameworkCoroutine;
use Hypervel\Coroutine\Waiter;
use Hypervel\Engine\Coroutine;
use Psr\Log\LoggerInterface;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_keys;
use function error_log;
use function hrtime;
use function max;

class Timer
{
    public const string STOP = 'stop';

    /**
     * Timer IDs mapped to coroutine IDs, or zero until creation publishes the ID.
     *
     * @var array<int, int>
     */
    private array $coroutines = [];

    /**
     * Timer IDs currently blocked in a cancellable coordinator wait.
     *
     * @var array<int, true>
     */
    private array $waiting = [];

    private int $id = 0;

    private static int $count = 0;

    private static int $round = 0;

    private readonly Waiter $waiter;

    /**
     * Create a new timer instance.
     */
    public function __construct(private ?LoggerInterface $logger = null)
    {
        $this->waiter = new Waiter(-1);
    }

    /**
     * Execute a callback after a given timeout or when the identifier is resumed.
     */
    public function after(float $timeout, callable $closure, string $identifier = Constants::WORKER_EXIT): int
    {
        $id = ++$this->id;
        $coordinator = CoordinatorManager::until($identifier);
        $this->coroutines[$id] = 0;
        $startedAt = hrtime(true);
        $callable = function () use ($timeout, $closure, $coordinator, $id, $startedAt): void {
            if (! isset($this->coroutines[$id])) {
                return;
            }

            try {
                ++Timer::$count;
                $isClosing = match (true) {
                    $timeout > 0 => $this->waitForInterval($id, $coordinator, $timeout, $startedAt), // Run after $timeout seconds.
                    $timeout === 0.0 => $coordinator->isClosing(), // Run immediately.
                    default => $this->waitForCoordinator($id, $coordinator), // Run until $identifier resume.
                };

                if (isset($this->coroutines[$id])) {
                    $closure($isClosing);
                }
            } finally {
                unset($this->coroutines[$id], $this->waiting[$id]);
                --Timer::$count;
            }
        };
        $wrapper = function (Closure $run) use ($id): void {
            if (isset($this->coroutines[$id])) {
                $this->coroutines[$id] = Coroutine::id();
            }

            $run();
        };

        try {
            FrameworkCoroutine::createOwned($callable, $wrapper, detached: true);
        } catch (Throwable $exception) {
            $this->clear($id);

            throw $exception;
        }

        return $id;
    }

    /**
     * Execute a callback repeatedly at a given interval until stopped or the identifier is resumed.
     */
    public function tick(float $timeout, callable $closure, string $identifier = Constants::WORKER_EXIT): int
    {
        $id = ++$this->id;
        $coordinator = CoordinatorManager::until($identifier);
        $this->coroutines[$id] = 0;
        $callable = function () use ($timeout, $closure, $coordinator, $id): void {
            if (! isset($this->coroutines[$id])) {
                return;
            }

            $round = 0;

            try {
                ++Timer::$count;

                while (isset($this->coroutines[$id])) {
                    $isClosing = $this->waitForInterval(
                        $id,
                        $coordinator,
                        max($timeout, 0.000001),
                        hrtime(true),
                    );

                    if (! isset($this->coroutines[$id])) {
                        break;
                    }

                    $result = null;
                    $canceledFailure = null;

                    try {
                        // Finish each callback's deferred cleanup before starting the next tick.
                        $result = $this->waiter->wait(static function () use ($closure, $isClosing, &$canceledFailure): mixed {
                            try {
                                return $closure($isClosing);
                            } catch (CanceledException) {
                                // Waiter reports a canceled child as a failure; a canceled callback stops the timer instead.
                                return self::STOP;
                            } catch (Throwable $exception) {
                                if (! FrameworkCoroutine::causedByCancellation($exception)) {
                                    throw $exception;
                                }

                                $canceledFailure = $exception;

                                return self::STOP;
                            }
                        });
                    } catch (CanceledException) {
                        break;
                    } catch (Throwable $exception) {
                        $this->reportFailure($exception);
                    }

                    if ($canceledFailure !== null) {
                        $this->reportFailure($canceledFailure);

                        break;
                    }

                    if ($result === self::STOP || $isClosing) {
                        break;
                    }

                    ++$round;
                    ++Timer::$round;
                }
            } finally {
                unset($this->coroutines[$id], $this->waiting[$id]);
                Timer::$round -= $round;
                --Timer::$count;
            }
        };
        $wrapper = function (Closure $run) use ($id): void {
            if (isset($this->coroutines[$id])) {
                $this->coroutines[$id] = Coroutine::id();
            }

            $run();
        };

        try {
            FrameworkCoroutine::createOwned($callable, $wrapper, detached: true);
        } catch (Throwable $exception) {
            $this->clear($id);

            throw $exception;
        }

        return $id;
    }

    /**
     * Report a failed tick to the configured logger or the PHP error log.
     */
    private function reportFailure(Throwable $exception): void
    {
        if ($this->logger !== null) {
            $this->logger->error((string) $exception);
        } else {
            error_log((string) $exception);
        }
    }

    /**
     * Wait for the timer interval or coordinator to resume.
     */
    private function waitForInterval(
        int $id,
        Coordinator $coordinator,
        float $timeout,
        int $startedAt,
    ): bool {
        while (isset($this->coroutines[$id])) {
            $remaining = $timeout - ((hrtime(true) - $startedAt) / 1_000_000_000);

            if ($remaining <= 0) {
                return $coordinator->isClosing();
            }

            // A timed coordinator wait can return before the monotonic interval has elapsed.
            if ($this->waitForCoordinator($id, $coordinator, $remaining)) {
                return true;
            }
        }

        return $coordinator->isClosing();
    }

    /**
     * Execute a callback when the identifier is resumed.
     */
    public function until(callable $closure, string $identifier = Constants::WORKER_EXIT): int
    {
        return $this->after(-1, $closure, $identifier);
    }

    /**
     * Clear a registered timer callback by its ID.
     */
    public function clear(int $id): void
    {
        $coroutineId = $this->coroutines[$id] ?? null;
        unset($this->coroutines[$id]);

        if ($coroutineId !== null && $coroutineId > 0 && isset($this->waiting[$id])) {
            // Removing only the registration would retain the waiting coroutine
            // and everything it captured until timeout or worker exit.
            Coroutine::cancelById($coroutineId);
        }
    }

    /**
     * Clear all registered timer callbacks.
     */
    public function clearAll(): void
    {
        foreach (array_keys($this->coroutines) as $id) {
            $this->clear($id);
        }
    }

    /**
     * Get the current timer statistics.
     *
     * @return array{num: int, round: int}
     */
    public static function stats(): array
    {
        return [
            'num' => Timer::$count,
            'round' => Timer::$round,
        ];
    }

    /**
     * Wait for the timer's coordinator while recording cancellable ownership.
     */
    private function waitForCoordinator(int $id, Coordinator $coordinator, float $timeout = -1): bool
    {
        $this->waiting[$id] = true;

        try {
            return $coordinator->yield($timeout);
        } finally {
            unset($this->waiting[$id]);
        }
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        Timer::$count = 0;
        Timer::$round = 0;
    }
}
