<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Concurrency;

use Carbon\CarbonInterval;
use Closure;
use Hypervel\Support\Defer\DeferredCallback;

interface Driver
{
    /**
     * Run the given tasks concurrently and return an array containing the results.
     *
     * @template TKey of array-key
     * @template TValue = mixed
     *
     * @param array<TKey, Closure(): TValue>|(Closure(): TValue) $tasks
     * @return ($tasks is Closure ? array{0: TValue} : array<TKey, TValue>)
     */
    public function run(Closure|array $tasks, CarbonInterval|int|null $timeout = null): array;

    /**
     * Defer the execution of the given tasks.
     *
     * @param array<array-key, Closure(): mixed>|(Closure(): mixed) $tasks
     */
    public function defer(Closure|array $tasks): DeferredCallback;
}
