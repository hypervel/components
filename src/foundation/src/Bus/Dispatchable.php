<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Bus;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Support\Fluent;
use SensitiveParameter;

use function value;

trait Dispatchable
{
    /**
     * Dispatch the job with the given arguments.
     */
    public static function dispatch(#[SensitiveParameter] mixed ...$arguments): PendingDispatch
    {
        return static::newPendingDispatch(new static(...$arguments));
    }

    /**
     * Dispatch the job with the given arguments if the given truth test passes.
     *
     * @return Fluent<array-key, mixed>|PendingDispatch
     */
    public static function dispatchIf(bool|Closure $boolean, #[SensitiveParameter] mixed ...$arguments): Fluent|PendingDispatch
    {
        if ($boolean instanceof Closure) {
            $dispatchable = new static(...$arguments);

            return value($boolean, $dispatchable)
                ? static::newPendingDispatch($dispatchable)
                : new Fluent;
        }

        return $boolean
            ? static::newPendingDispatch(new static(...$arguments))
            : new Fluent;
    }

    /**
     * Dispatch the job with the given arguments unless the given truth test passes.
     *
     * @return Fluent<array-key, mixed>|PendingDispatch
     */
    public static function dispatchUnless(bool|Closure $boolean, #[SensitiveParameter] mixed ...$arguments): Fluent|PendingDispatch
    {
        if ($boolean instanceof Closure) {
            $dispatchable = new static(...$arguments);

            return ! value($boolean, $dispatchable)
                ? static::newPendingDispatch($dispatchable)
                : new Fluent;
        }

        return ! $boolean
            ? static::newPendingDispatch(new static(...$arguments))
            : new Fluent;
    }

    /**
     * Dispatch a command to its appropriate handler in the current process.
     *
     * Queueable jobs will be dispatched to the "sync" queue.
     */
    public static function dispatchSync(mixed ...$arguments): mixed
    {
        return Container::getInstance()
            ->make(Dispatcher::class)
            ->dispatchSync(new static(...$arguments));
    }

    /**
     * Dispatch a command to its appropriate handler after the current process.
     */
    public static function dispatchAfterResponse(#[SensitiveParameter] mixed ...$arguments): mixed
    {
        return static::dispatch(...$arguments)->afterResponse();
    }

    /**
     * Set the jobs that should run if this job is successful.
     *
     * @param array<array-key, null|array<array-key, mixed>|object> $chain
     */
    public static function withChain(array $chain): PendingChain
    {
        return new PendingChain(static::class, $chain);
    }

    /**
     * Create a new pending job dispatch instance.
     */
    protected static function newPendingDispatch(mixed $job): PendingDispatch
    {
        return new PendingDispatch($job);
    }
}
