<?php

declare(strict_types=1);

namespace Hypervel\Concurrency;

use Carbon\CarbonInterval;
use Closure;
use Hypervel\Contracts\Concurrency\Driver;
use Hypervel\Support\Arr;
use Hypervel\Support\Defer\DeferredCallback;

use function Hypervel\Support\defer;

class SyncDriver implements Driver
{
    /**
     * Run the given tasks sequentially and return an array containing the results.
     *
     * The timeout argument is accepted for driver compatibility and is not
     * applied to synchronous tasks.
     */
    public function run(Closure|array $tasks, CarbonInterval|int|null $timeout = null): array
    {
        $results = [];

        foreach (Arr::wrap($tasks) as $key => $task) {
            $results[$key] = $task();
        }

        return $results;
    }

    /**
     * Start the given tasks in the background after the current task has finished.
     */
    public function defer(Closure|array $tasks): DeferredCallback
    {
        return defer(static function () use ($tasks): void {
            // Iterate directly rather than via Collection::each(), which stops if a task returns false.
            foreach (Arr::wrap($tasks) as $task) {
                $task();
            }
        });
    }
}
