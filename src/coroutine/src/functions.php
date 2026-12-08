<?php

declare(strict_types=1);

namespace Hypervel\Coroutine;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Coroutine\Exceptions\ChildTerminationTimeoutException;
use Hypervel\Coroutine\Exceptions\WaitTimeoutException;
use RuntimeException;
use Swoole\Runtime;

use function is_array;
use function is_callable;

/**
 * @param callable[] $callables
 * @param int $concurrent if $concurrent is equal to 0, that means unlimited
 * @param array<array-key>|bool $copyContext When set, parent coroutine context is copied to each child.
 *                                           false = fresh context (default), true or empty array = copy all keys, non-empty array = copy listed keys only.
 *                                           Objects stored directly in context are shared by reference by default. Values implementing
 *                                           Hypervel\Context\ReplicableContext are copied via replicate(), while values implementing
 *                                           Hypervel\Context\NonCopyableContext are omitted.
 * @return array<array-key, mixed>
 */
function parallel(array $callables, int $concurrent = 0, bool|array $copyContext = false): array
{
    $parallel = new Parallel($concurrent, $copyContext);
    foreach ($callables as $key => $callable) {
        $parallel->add($callable, $key);
    }
    return $parallel->wait();
}

/**
 * @template TReturn
 *
 * @param Closure():TReturn $closure
 * @param array<array-key>|bool $copyContext When set, parent coroutine context is copied to the child.
 *                                           false = fresh context (default), true or empty array = copy all keys, non-empty array = copy listed keys only.
 *                                           Objects stored directly in context are shared by reference by default. Values implementing
 *                                           Hypervel\Context\ReplicableContext are copied via replicate(), while values implementing
 *                                           Hypervel\Context\NonCopyableContext are omitted.
 * @param bool $waitForChildTermination Wait without a limit for a canceled child to terminate: after the cleanup allowance on timeout, and before the waiting coroutine's own cancellation propagates
 * @return TReturn
 * @throws WaitTimeoutException When the wait times out
 * @throws ChildTerminationTimeoutException When a canceled child outlives the cleanup allowance in strict mode
 */
function wait(
    Closure $closure,
    ?float $timeout = null,
    bool|array $copyContext = false,
    bool $waitForChildTermination = false,
): mixed {
    return Container::getInstance()
        ->make(Waiter::class)
        ->wait($closure, $timeout, $copyContext, $waitForChildTermination);
}

/**
 * @param array<array-key>|bool $copyContext When set, parent coroutine context is copied to the child.
 *                                           false = fresh context (default), true or empty array = copy all keys, non-empty array = copy listed keys only.
 *                                           Objects stored directly in context are shared by reference by default. Values implementing
 *                                           Hypervel\Context\ReplicableContext are copied via replicate(), while values implementing
 *                                           Hypervel\Context\NonCopyableContext are omitted.
 */
function co(callable $callable, bool|array $copyContext = false): int
{
    return $copyContext === false
        ? Coroutine::create($callable)
        : Coroutine::fork($callable, is_array($copyContext) ? $copyContext : []);
}

// defer() wrapper was removed intentionally. Use Coroutine::defer() directly for
// coroutine-exit cleanup. The global defer() helper in foundation provides Laravel-style
// lifecycle-aware deferred callbacks — having two functions named "defer" with different
// semantics caused import ambiguity bugs. Do not re-add this wrapper.

/**
 * @param array<array-key>|bool $copyContext When set, parent coroutine context is copied to the child.
 *                                           false = fresh context (default), true or empty array = copy all keys, non-empty array = copy listed keys only.
 *                                           Objects stored directly in context are shared by reference by default. Values implementing
 *                                           Hypervel\Context\ReplicableContext are copied via replicate(), while values implementing
 *                                           Hypervel\Context\NonCopyableContext are omitted.
 */
function go(callable $callable, bool|array $copyContext = false): int
{
    return $copyContext === false
        ? Coroutine::create($callable)
        : Coroutine::fork($callable, is_array($copyContext) ? $copyContext : []);
}

/**
 * Run callable in non-coroutine environment, all hook functions by Swoole only available in the callable.
 *
 * @param array{0: callable, ...<int, mixed>}|callable $callbacks
 */
function run(callable|array $callbacks, int $flags = SWOOLE_HOOK_ALL): bool
{
    if (Coroutine::inCoroutine()) {
        throw new RuntimeException('Function \'run\' only execute in non-coroutine environment.');
    }

    $previousFlags = Runtime::getHookFlags();
    Runtime::enableCoroutine($flags);

    try {
        return is_callable($callbacks)
            ? \Swoole\Coroutine\run($callbacks)
            : \Swoole\Coroutine\run(...$callbacks);
    } finally {
        Runtime::enableCoroutine($previousFlags);
    }
}
