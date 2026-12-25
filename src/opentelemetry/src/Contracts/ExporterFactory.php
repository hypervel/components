<?php

declare(strict_types=1);

namespace Hypervel\OpenTelemetry\Contracts;

use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use OpenTelemetry\SDK\Metrics\MetricExporterInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use SensitiveParameter;

interface ExporterFactory
{
    /**
     * Create a span exporter.
     *
     * @param array<string, mixed> $config
     */
    public function spanExporter(#[SensitiveParameter] array $config): SpanExporterInterface;

    /**
     * Create a metric exporter.
     *
     * @param array<string, mixed> $config
     */
    public function metricExporter(#[SensitiveParameter] array $config): MetricExporterInterface;

    /**
     * Create a log-record exporter.
     *
     * @param array<string, mixed> $config
     */
    public function logExporter(#[SensitiveParameter] array $config): LogRecordExporterInterface;
}
