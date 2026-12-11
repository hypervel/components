<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use Hypervel\ClickHouse\Query\Column;
use Hypervel\ClickHouse\Query\Extremes;
use Hypervel\ClickHouse\Query\Progress;
use Hypervel\ClickHouse\Query\Summary;
use Hypervel\Contracts\Container\Transient;
use stdClass;

use function array_replace;
use function json_decode;
use function strtolower;

class Response implements Transient
{
    public string $endpoint;

    public int $status = 0;

    public ?int $exceptionCode = null;

    public ?string $exceptionTag = null;

    public ?string $exception = null;

    public int $curlError = 0;

    public bool $sent = false;

    public bool $transferCompleted = false;

    public ?string $format = null;

    public ?string $serverDisplayName = null;

    public ?string $timezone = null;

    /** @var null|list<Column> */
    public ?array $columns = null;

    public ?stdClass $totals = null;

    public ?Extremes $extremes = null;

    public ?int $rowsBeforeLimitAtLeast = null;

    public bool $completed = false;

    /** @var array<string, int|string> */
    protected array $headerCounters = [];

    /** @var array<string, int|string> */
    protected array $progressCounters = [];

    /**
     * Create metadata belonging to one HTTP execution attempt.
     */
    public function __construct(public string $queryId)
    {
    }

    /**
     * Capture known response headers without retaining authentication or arbitrary headers.
     */
    public function recordHeader(string $name, string $value): void
    {
        match (strtolower($name)) {
            'x-clickhouse-query-id' => $this->queryId = $value,
            'x-clickhouse-exception-code' => $this->exceptionCode = (int) $value,
            'x-clickhouse-exception-tag' => $this->exceptionTag = $value,
            'x-clickhouse-format' => $this->format = $value,
            'x-clickhouse-server-display-name' => $this->serverDisplayName = $value,
            'x-clickhouse-timezone' => $this->timezone = $value,
            'x-clickhouse-summary' => $this->headerCounters = json_decode($value, associative: true, flags: JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR),
            default => null,
        };
    }

    /**
     * Replace supplied cumulative progress fields without summing successive packets.
     */
    public function recordProgress(stdClass $progress): void
    {
        foreach (['read_rows', 'read_bytes', 'total_rows_to_read', 'written_rows', 'written_bytes', 'elapsed_ns'] as $field) {
            if (isset($progress->{$field})) {
                $this->progressCounters[$field] = $progress->{$field};
            }
        }
    }

    /**
     * Get a snapshot of the latest progress supplied by packets.
     */
    public function progress(): Progress
    {
        return new Progress(
            readRows: (int) ($this->progressCounters['read_rows'] ?? 0),
            readBytes: (int) ($this->progressCounters['read_bytes'] ?? 0),
            totalRowsToRead: (int) ($this->progressCounters['total_rows_to_read'] ?? 0),
            writtenRows: (int) ($this->progressCounters['written_rows'] ?? 0),
            writtenBytes: (int) ($this->progressCounters['written_bytes'] ?? 0),
            elapsedNanoseconds: (int) ($this->progressCounters['elapsed_ns'] ?? 0),
        );
    }

    /**
     * Combine final progress with header-only counters from the server.
     */
    public function summary(): Summary
    {
        // HTTP headers can precede execution, so packet values take precedence even
        // when a later header callback supplies another summary snapshot.
        $counters = array_replace($this->headerCounters, $this->progressCounters);

        return new Summary(
            readRows: (int) ($counters['read_rows'] ?? 0),
            readBytes: (int) ($counters['read_bytes'] ?? 0),
            writtenRows: (int) ($counters['written_rows'] ?? 0),
            writtenBytes: (int) ($counters['written_bytes'] ?? 0),
            totalRowsToRead: (int) ($counters['total_rows_to_read'] ?? 0),
            resultRows: (int) ($counters['result_rows'] ?? 0),
            resultBytes: (int) ($counters['result_bytes'] ?? 0),
            elapsedNanoseconds: (int) ($counters['elapsed_ns'] ?? 0),
            memoryUsage: (int) ($counters['memory_usage'] ?? 0),
        );
    }
}
