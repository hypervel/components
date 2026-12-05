<?php

declare(strict_types=1);

namespace Hypervel\Tests\OpenTelemetry\Fixtures;

use OpenTelemetry\SDK\Metrics\Data\Metric;

trait CountsMetricDataPoints
{
    /**
     * Count recorded points, including when the exporter omits an empty metric.
     *
     * @param iterable<Metric> $metrics
     */
    private function pointCount(iterable $metrics, string $name): int
    {
        $count = 0;
        foreach ($metrics as $metric) {
            if ($metric->name === $name) {
                $count += $metric->data->dataPointCount();
            }
        }

        return $count;
    }
}
