<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Engine;

use ArrayObject;
use Hypervel\Engine\Exceptions\CoroutineDestroyedException;
use Hypervel\Engine\Exceptions\RunningInNonCoroutineException;
use Hypervel\Support\Attributes\BootOnly;

interface CoroutineInterface
{
    /**
     * @param callable $callable [required]
     */
    public function __construct(callable $callable);

    public function execute(mixed ...$data): static;

    /**
     * Get the coroutine ID.
     */
    public function getId(): int;

    /**
     * Create and execute a new coroutine.
     */
    public static function create(callable $callable, mixed ...$data): static;

    /**
     * @return int returns coroutine id from current coroutine, -1 in non coroutine environment
     */
    public static function id(): int;

    /**
     * Returns the parent coroutine ID.
     * Returns 0 when running in the top level coroutine.
     * @throws RunningInNonCoroutineException when running in non-coroutine context
     * @throws CoroutineDestroyedException when the coroutine has been destroyed
     */
    public static function pid(?int $id = null): int;

    /**
     * Set the process-wide coroutine configuration.
     *
     * The configuration affects every coroutine subsequently created in
     * the worker process.
     *
     * @param array<string, mixed> $config
     */
    #[BootOnly]
    public static function set(array $config): void;

    /**
     * Get the coroutine context.
     *
     * @param null|int $id coroutine id
     * @return null|ArrayObject<array-key, mixed>
     */
    public static function getContextFor(?int $id = null): ?ArrayObject;

    /**
     * Execute callback when coroutine destruct.
     */
    public static function defer(callable $callable): void;

    /**
     * Yield the current coroutine.
     */
    public static function yield(): bool;

    /**
     * Resume the coroutine by coroutine ID.
     */
    public static function resumeById(int $id): bool;

    /**
     * Cancel the coroutine by coroutine ID.
     *
     * @param mixed $reason non-null values require $throwException and are available through the cancellation exception's getReason()
     */
    public static function cancelById(int $id, bool $throwException = false, mixed $reason = null): bool;

    /**
     * Determine whether the current coroutine was canceled.
     *
     * This state must be inspected at the cancellation boundary. It returns
     * false outside a coroutine.
     */
    public static function isCanceled(): bool;

    /**
     * Wait for the given coroutines to finish.
     *
     * A false return may mean that no supplied coroutine remained active or
     * that the timeout elapsed. It is not a general failure signal.
     *
     * @param list<int> $coroutineIds
     */
    public static function join(array $coroutineIds, float $timeout = -1): bool;

    /**
     * Get the coroutine stats.
     *
     * @return array<string, int>
     */
    public static function stats(): array;

    /**
     * Check if a coroutine exists or not.
     */
    public static function exists(int $id): bool;

    /**
     * @return iterable<int> returns all coroutine IDs
     */
    public static function list(): iterable;
}
