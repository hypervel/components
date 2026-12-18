<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Http\Fixtures;

use Hypervel\OpenTelemetry\Contracts\ExporterFactory;
use OpenTelemetry\SDK\Logs\Exporter\NoopExporter;
use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter as Metrics;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter as Spans;
use Override;

/**
 * Collect one batch at a time without a network connection.
 */
final class TelemetryExporters implements ExporterFactory
{
    public readonly Spans $spans;

    public readonly Metrics $metrics;

    /**
     * Create the in-memory exporters.
     */
    public function __construct()
    {
        $this->spans = new Spans;
        $this->metrics = new Metrics;
    }

    /**
     * Return the span exporter drained between request batches.
     */
    #[Override]
    public function spanExporter(array $config): Spans
    {
        return $this->spans;
    }

    /**
     * Return the metric exporter used to check warmup output.
     */
    #[Override]
    public function metricExporter(array $config): Metrics
    {
        return $this->metrics;
    }

    /**
     * Discard log records.
     */
    #[Override]
    public function logExporter(array $config): LogRecordExporterInterface
    {
        return new NoopExporter;
    }
}
