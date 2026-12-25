<?php

declare(strict_types=1);

namespace Hypervel\OpenTelemetry\Exporters;

use Hypervel\OpenTelemetry\Contracts\ExporterFactory;
use OpenTelemetry\SDK\Logs\Exporter\ConsoleExporter;
use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use OpenTelemetry\SDK\Metrics\MetricExporter\ConsoleMetricExporter;
use OpenTelemetry\SDK\Metrics\MetricExporterInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\ConsoleSpanExporter;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use SensitiveParameter;

class ConsoleExporterFactory implements ExporterFactory
{
    /**
     * Create a console span exporter.
     */
    public function spanExporter(#[SensitiveParameter] array $config): SpanExporterInterface
    {
        return new ConsoleSpanExporter(transport: new ConsoleTransport);
    }

    /**
     * Create a console metric exporter.
     */
    public function metricExporter(#[SensitiveParameter] array $config): MetricExporterInterface
    {
        return new ConsoleMetricExporter(transport: new ConsoleTransport);
    }

    /**
     * Create a console log-record exporter.
     */
    public function logExporter(#[SensitiveParameter] array $config): LogRecordExporterInterface
    {
        return new ConsoleExporter(transport: new ConsoleTransport);
    }
}
