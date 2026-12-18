<?php

declare(strict_types=1);

namespace Hypervel\Tests\OpenTelemetry\Fixtures;

use ArrayObject;
use Hypervel\OpenTelemetry\Contracts\ExporterFactory;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as InMemoryLogExporter;
use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter as InMemoryMetricExporter;
use OpenTelemetry\SDK\Metrics\MetricExporterInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter as InMemorySpanExporter;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

class RecordingExporterFactory implements ExporterFactory
{
    public InMemorySpanExporter $spanExporter;

    public InMemoryMetricExporter $metricExporter;

    public InMemoryLogExporter $logExporter;

    /**
     * Create recording exporters for every signal.
     */
    public function __construct()
    {
        $this->spanExporter = new InMemorySpanExporter(new ArrayObject);
        $this->metricExporter = new InMemoryMetricExporter(new ArrayObject);
        $this->logExporter = new InMemoryLogExporter(new ArrayObject);
    }

    /**
     * Return the recording span exporter.
     */
    public function spanExporter(array $config): SpanExporterInterface
    {
        return $this->spanExporter;
    }

    /**
     * Return the recording metric exporter.
     */
    public function metricExporter(array $config): MetricExporterInterface
    {
        return $this->metricExporter;
    }

    /**
     * Return the recording log exporter.
     */
    public function logExporter(array $config): LogRecordExporterInterface
    {
        return $this->logExporter;
    }
}
