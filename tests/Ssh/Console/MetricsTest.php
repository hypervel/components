<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Console;

use Hypervel\Ssh\Console\Metrics;
use Hypervel\Ssh\Console\ResourceSnapshot;
use Hypervel\Ssh\Pool\PoolManager;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

use function dirname;
use function ini_set;
use function sys_get_temp_dir;

class MetricsTest extends TestCase
{
    /**
     * Assert streaming totals and rates are calculated.
     */
    public function testCalculatesStreamingTotalsAndRates(): void
    {
        $metrics = new Metrics(10);
        $metrics->record(1_000_000, 1_048_576);
        $metrics->failed(3_000_000, 1_048_576);

        $this->assertSame([
            'operations' => 2,
            'failures' => 1,
            'bytes' => 2_097_152,
            'retained_samples' => 2,
            'mean_ms' => 2.0,
            'min_ms' => 1.0,
            'max_ms' => 3.0,
            'p50_ms' => 1.0,
            'p95_ms' => 3.0,
            'p99_ms' => 3.0,
            'ops_per_second' => 1.0,
            'mebibytes_per_second' => 1.0,
        ], $metrics->toArray(2.0));
    }

    /**
     * Assert nearest-rank percentiles use every exact benchmark sample.
     */
    public function testCalculatesNearestRankPercentiles(): void
    {
        $metrics = new Metrics(5);

        foreach ([5, 1, 4, 2, 3] as $milliseconds) {
            $metrics->record($milliseconds * 1_000_000);
        }

        $values = $metrics->toArray(1.0);

        $this->assertSame(3.0, $values['p50_ms']);
        $this->assertSame(5.0, $values['p95_ms']);
        $this->assertSame(5.0, $values['p99_ms']);
    }

    /**
     * Assert duration samples are bounded without losing totals.
     */
    public function testBoundsSamplesWithoutLosingTotals(): void
    {
        $metrics = new Metrics(2);

        $metrics->record(1_000_000, 10);
        $metrics->record(2_000_000, 20);
        $metrics->record(100_000_000, 30);

        $values = $metrics->toArray(1.0);

        $this->assertSame(3, $values['operations']);
        $this->assertSame(60, $values['bytes']);
        $this->assertSame(2, $values['retained_samples']);
        $this->assertSame(2.0, $values['p99_ms']);
        $this->assertSame(100.0, $values['max_ms']);
    }

    /**
     * Assert zero-sample totals retain no percentile data.
     */
    public function testZeroSampleLimitKeepsStreamingTotalsOnly(): void
    {
        $metrics = new Metrics(0);
        $metrics->record(1_000_000, 100);

        $values = $metrics->toArray(1.0);

        $this->assertSame(1, $values['operations']);
        $this->assertSame(0, $values['retained_samples']);
        $this->assertNull($values['p50_ms']);
        $this->assertSame(1.0, $values['mean_ms']);
    }

    /**
     * Assert reset clears a reporting window.
     */
    public function testResetClearsTheReportingWindow(): void
    {
        $metrics = new Metrics(10);
        $metrics->failed(1_000_000, 10);

        $metrics->reset();

        $this->assertSame([
            'operations' => 0,
            'failures' => 0,
            'bytes' => 0,
            'retained_samples' => 0,
            'mean_ms' => null,
            'min_ms' => null,
            'max_ms' => null,
            'p50_ms' => null,
            'p95_ms' => null,
            'p99_ms' => null,
            'ops_per_second' => 0.0,
            'mebibytes_per_second' => 0.0,
        ], $metrics->toArray(0.0));
    }

    /**
     * Assert negative sample limits are rejected.
     */
    public function testRejectsNegativeSampleLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Metrics(-1);
    }

    /**
     * Assert negative measurements are rejected.
     */
    public function testRejectsNegativeMeasurements(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $metrics = new Metrics(1);
        try {
            $metrics->failed(-1);
        } finally {
            $this->assertSame(0, $metrics->failures());
        }
    }

    /**
     * Assert process and SSH resource values are captured.
     */
    public function testCapturesResourceSnapshot(): void
    {
        $snapshot = ResourceSnapshot::capture(new MetricsTestPoolManager);
        $values = $snapshot->toArray();

        $this->assertGreaterThan(0, $values['heap_bytes']);
        $this->assertGreaterThanOrEqual($values['heap_bytes'], $values['peak_heap_bytes']);
        $this->assertTrue($values['resident_bytes'] === null || $values['resident_bytes'] > 0);
        $this->assertTrue($values['open_file_descriptors'] === null || $values['open_file_descriptors'] > 0);
        $this->assertGreaterThan(0, $values['coroutines']);
        $this->assertSame(7, $values['session_reservations']);
    }

    #[RunInSeparateProcess]
    public function testCapturesResourceSnapshotWhenProcCannotBeRead(): void
    {
        // PHPUnit returns this process's result through the temporary directory.
        ini_set('open_basedir', dirname(__DIR__, 3) . PATH_SEPARATOR . sys_get_temp_dir());

        $snapshot = ResourceSnapshot::capture(new MetricsTestPoolManager);

        $this->assertNull($snapshot->residentBytes);
        $this->assertNull($snapshot->openFileDescriptors);
    }
}

class MetricsTestPoolManager extends PoolManager
{
    public function __construct()
    {
    }

    /**
     * Get the reserved session count for the snapshot.
     */
    public function getSessionReservationCount(): int
    {
        return 7;
    }
}
