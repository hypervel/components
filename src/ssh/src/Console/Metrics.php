<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Console;

use InvalidArgumentException;

use function ceil;
use function count;
use function max;
use function min;
use function sort;

class Metrics
{
    protected int $operations = 0;

    protected int $failures = 0;

    protected int $bytes = 0;

    protected int $durationNanoseconds = 0;

    protected ?int $minimumNanoseconds = null;

    protected ?int $maximumNanoseconds = null;

    /**
     * @var list<int>
     */
    protected array $samples = [];

    public function __construct(protected int $sampleLimit)
    {
        if ($sampleLimit < 0) {
            throw new InvalidArgumentException('Metric sample limits must not be negative.');
        }
    }

    /**
     * Record one successful operation.
     */
    public function record(int $durationNanoseconds, int $bytes = 0): void
    {
        $this->recordAttempt($durationNanoseconds, $bytes);
    }

    /**
     * Record one failed operation.
     */
    public function failed(int $durationNanoseconds, int $bytes = 0): void
    {
        $this->recordAttempt($durationNanoseconds, $bytes);
        ++$this->failures;
    }

    /**
     * Get the number of recorded operations.
     */
    public function operations(): int
    {
        return $this->operations;
    }

    /**
     * Get the number of failed operations.
     */
    public function failures(): int
    {
        return $this->failures;
    }

    /**
     * Get the number of recorded bytes.
     */
    public function bytes(): int
    {
        return $this->bytes;
    }

    /**
     * Get the number of retained duration samples.
     */
    public function retainedSamples(): int
    {
        return count($this->samples);
    }

    /**
     * Reset all recorded values.
     */
    public function reset(): void
    {
        $this->operations = 0;
        $this->failures = 0;
        $this->bytes = 0;
        $this->durationNanoseconds = 0;
        $this->minimumNanoseconds = null;
        $this->maximumNanoseconds = null;
        $this->samples = [];
    }

    /**
     * Get the recorded metrics as serializable values.
     *
     * @return array{operations: int, failures: int, bytes: int, retained_samples: int, mean_ms: null|float, min_ms: null|float, max_ms: null|float, p50_ms: null|float, p95_ms: null|float, p99_ms: null|float, ops_per_second: float, mebibytes_per_second: float}
     */
    public function toArray(float $elapsedSeconds): array
    {
        $samples = $this->samples;
        sort($samples, SORT_NUMERIC);

        return [
            'operations' => $this->operations,
            'failures' => $this->failures,
            'bytes' => $this->bytes,
            'retained_samples' => count($samples),
            'mean_ms' => $this->operations === 0
                ? null
                : $this->nanosecondsToMilliseconds($this->durationNanoseconds / $this->operations),
            'min_ms' => $this->minimumNanoseconds === null
                ? null
                : $this->nanosecondsToMilliseconds($this->minimumNanoseconds),
            'max_ms' => $this->maximumNanoseconds === null
                ? null
                : $this->nanosecondsToMilliseconds($this->maximumNanoseconds),
            'p50_ms' => $this->percentile($samples, 50),
            'p95_ms' => $this->percentile($samples, 95),
            'p99_ms' => $this->percentile($samples, 99),
            'ops_per_second' => $elapsedSeconds > 0
                ? $this->operations / $elapsedSeconds
                : 0.0,
            'mebibytes_per_second' => $elapsedSeconds > 0
                ? ($this->bytes / 1024 / 1024) / $elapsedSeconds
                : 0.0,
        ];
    }

    /**
     * Record one attempted operation.
     */
    protected function recordAttempt(int $durationNanoseconds, int $bytes): void
    {
        if ($durationNanoseconds < 0 || $bytes < 0) {
            throw new InvalidArgumentException('Metric durations and byte counts must not be negative.');
        }

        ++$this->operations;
        $this->bytes += $bytes;
        $this->durationNanoseconds += $durationNanoseconds;
        $this->minimumNanoseconds = min($this->minimumNanoseconds ?? $durationNanoseconds, $durationNanoseconds);
        $this->maximumNanoseconds = max($this->maximumNanoseconds ?? $durationNanoseconds, $durationNanoseconds);

        if (count($this->samples) < $this->sampleLimit) {
            $this->samples[] = $durationNanoseconds;
        }
    }

    /**
     * Calculate a nearest-rank percentile in milliseconds.
     *
     * @param list<int> $sortedSamples
     */
    protected function percentile(array $sortedSamples, int $percentile): ?float
    {
        if ($sortedSamples === []) {
            return null;
        }

        $index = max(0, (int) ceil(($percentile / 100) * count($sortedSamples)) - 1);

        return $this->nanosecondsToMilliseconds($sortedSamples[$index]);
    }

    /**
     * Convert nanoseconds to milliseconds.
     */
    protected function nanosecondsToMilliseconds(float|int $nanoseconds): float
    {
        return $nanoseconds / 1e6;
    }
}
