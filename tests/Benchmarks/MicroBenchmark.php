<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

use function array_diff;
use function array_keys;
use function count;
use function explode;
use function filter_var;
use function function_exists;
use function gc_collect_cycles;
use function getopt;
use function hrtime;
use function Hypervel\Coroutine\run;
use function implode;
use function intdiv;
use function is_array;
use function json_encode;
use function max;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function opcache_get_status;
use function printf;
use function sort;

/**
 * Times tight loops over one function for before-and-after comparisons.
 *
 * A scenario is a closure that runs its operation the given number of times, so the
 * timed region holds only the scenario's own loop. Scenarios run inside a coroutine,
 * as request code does.
 */
final class MicroBenchmark
{
    /**
     * Measure the selected scenarios and print one row per scenario, or a JSON report.
     *
     * @param array<string, Closure(int): mixed> $scenarios
     */
    public static function run(array $scenarios): void
    {
        $options = getopt('', ['scenarios:', 'samples:', 'sample-ms:', 'operations:', 'json'], $restIndex) ?: [];

        if ($restIndex < count($GLOBALS['argv'])) {
            throw new InvalidArgumentException('Unknown argument: ' . $GLOBALS['argv'][$restIndex]);
        }

        $names = isset($options['scenarios']) ? explode(',', $options['scenarios']) : array_keys($scenarios);
        $unknown = array_diff($names, array_keys($scenarios));

        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown scenarios: ' . implode(', ', $unknown));
        }

        $samples = self::integerOption($options, 'samples', 7);
        $sampleNanoseconds = self::integerOption($options, 'sample-ms', 200) * 1_000_000;
        $operations = self::integerOption($options, 'operations', null);
        $results = [];

        self::runInCoroutine(static function () use ($scenarios, $names, $samples, $sampleNanoseconds, $operations, &$results): void {
            foreach ($names as $name) {
                $results[$name] = self::measure($scenarios[$name], $samples, $sampleNanoseconds, $operations);
            }
        });

        if (isset($options['json'])) {
            // The ini settings can differ from what is running, so the status reports OPcache and JIT as they are.
            $opcache = function_exists('opcache_get_status') ? opcache_get_status(false) : false;

            echo json_encode([
                'php' => PHP_VERSION,
                'opcache' => is_array($opcache) && $opcache['opcache_enabled'],
                'jit' => is_array($opcache) && ($opcache['jit']['on'] ?? false),
                'scenarios' => $results,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";

            return;
        }

        printf("%-36s %12s %12s %12s %10s\n", 'scenario', 'median ns', 'min ns', 'max ns', 'bytes');

        foreach ($results as $name => $result) {
            printf(
                "%-36s %12.1f %12.1f %12.1f %10d\n",
                $name,
                $result['median_ns'],
                $result['min_ns'],
                $result['max_ns'],
                $result['bytes'],
            );
        }
    }

    /**
     * Run a benchmark callback and rethrow failures outside Swoole so the caller can clean up.
     *
     * @param Closure(): mixed $callback
     */
    public static function runInCoroutine(Closure $callback): void
    {
        $failure = null;
        $completed = run(static function () use ($callback, &$failure): void {
            try {
                $callback();
            } catch (Throwable $exception) {
                $failure = $exception;
            }
        });

        if ($failure !== null) {
            throw $failure;
        }

        if (! $completed) {
            throw new RuntimeException('The benchmark coroutine did not complete.');
        }
    }

    /**
     * Read an integer option of at least one, or return the default when it was not given.
     *
     * @param array<string, mixed> $options
     */
    private static function integerOption(array $options, string $name, ?int $default): ?int
    {
        if (! isset($options[$name])) {
            return $default;
        }

        $value = filter_var($options[$name], FILTER_VALIDATE_INT);

        if ($value === false || $value < 1) {
            throw new InvalidArgumentException("--{$name} must be an integer of at least 1.");
        }

        return $value;
    }

    /**
     * Measure one scenario: nanoseconds per operation over the samples, and the peak heap one operation adds.
     *
     * @param Closure(int): mixed $scenario
     * @return array{operations: int, median_ns: float, min_ns: float, max_ns: float, bytes: int}
     */
    private static function measure(Closure $scenario, int $samples, int $sampleNanoseconds, ?int $operations): array
    {
        // The first call pays for autoloading and cache fills, so it is not timed or used to size a sample.
        $scenario(1);

        if ($operations === null) {
            $calibration = 1;

            do {
                $started = hrtime(true);
                $scenario($calibration);
                $elapsed = hrtime(true) - $started;
                $calibration *= 2;
            } while ($elapsed < 10_000_000 && $calibration < 1 << 30);

            $operations = max(1, (int) ($calibration / 2 * $sampleNanoseconds / max(1, $elapsed)));
        }

        gc_collect_cycles();
        memory_reset_peak_usage();
        $heap = memory_get_usage();
        $scenario(1);
        $bytes = memory_get_peak_usage() - $heap;

        $timings = [];

        for ($sample = 0; $sample < $samples; ++$sample) {
            gc_collect_cycles();
            $started = hrtime(true);
            $scenario($operations);
            $timings[] = (hrtime(true) - $started) / $operations;
        }

        sort($timings);
        $middle = intdiv($samples, 2);

        return [
            'operations' => $operations,
            'median_ns' => $samples % 2 === 1 ? $timings[$middle] : ($timings[$middle - 1] + $timings[$middle]) / 2,
            'min_ns' => $timings[0],
            'max_ns' => $timings[count($timings) - 1],
            'bytes' => $bytes,
        ];
    }
}
