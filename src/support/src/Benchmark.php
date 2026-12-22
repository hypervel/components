<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Closure;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;

use function array_map;
use function gc_collect_cycles;
use function hrtime;
use function number_format;

class Benchmark
{
    use Macroable;

    /**
     * Measure a callable or array of callables over the given number of iterations.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, callable>|Closure $benchmarkables
     * @return ($benchmarkables is Closure ? float : array<TKey, float|int>)
     *
     * @throws InvalidArgumentException
     */
    public static function measure(Closure|array $benchmarkables, int $iterations = 1): array|float
    {
        if ($iterations < 1) {
            throw new InvalidArgumentException('The number of iterations must be positive.');
        }

        $measure = static function (callable $callback) use ($iterations): float|int {
            $total = 0;

            for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                gc_collect_cycles();

                $start = hrtime(true);

                $callback();

                $total += (hrtime(true) - $start) / 1_000_000;
            }

            return $total / $iterations;
        };

        return $benchmarkables instanceof Closure
            ? $measure($benchmarkables)
            : array_map($measure, $benchmarkables);
    }

    /**
     * Measure a callable once and return the result and duration in milliseconds.
     *
     * @template TReturn of mixed
     *
     * @param (callable(): TReturn) $callback
     * @return array{0: TReturn, 1: float|int}
     */
    public static function value(callable $callback): array
    {
        gc_collect_cycles();

        $start = hrtime(true);

        $result = $callback();

        return [$result, (hrtime(true) - $start) / 1_000_000];
    }

    /**
     * Measure a callable or array of callables over the given number of iterations, then dump and die.
     *
     * @param array<callable>|Closure $benchmarkables
     */
    public static function dd(Closure|array $benchmarkables, int $iterations = 1): never
    {
        $result = (new Collection(static::measure(Arr::wrap($benchmarkables), $iterations)))
            ->map(fn ($average) => number_format($average, 3) . 'ms')
            ->when($benchmarkables instanceof Closure, fn ($c) => $c->first(), fn ($c) => $c->all());

        dd($result);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
