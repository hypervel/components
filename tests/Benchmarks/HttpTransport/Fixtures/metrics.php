<?php

declare(strict_types=1);

/**
 * Return latency percentiles and the slowest observation in milliseconds.
 */
function percentiles(array $values): array
{
    sort($values, SORT_NUMERIC);

    return [
        'p50' => $values[(int) ceil(count($values) * 0.5) - 1],
        'p95' => $values[(int) ceil(count($values) * 0.95) - 1],
        'max' => $values[array_key_last($values)],
    ];
}

/**
 * Read current Linux process resources without including the origin process.
 */
function resources(): array
{
    $status = file_get_contents('/proc/self/status');
    preg_match('/^VmRSS:\s+(\d+) kB$/m', $status, $resident);

    return [
        'heap_bytes' => memory_get_usage(),
        'rss_bytes' => (int) $resident[1] * 1024,
        'open_fds' => count(scandir('/proc/self/fd')) - 2,
    ];
}
