<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Events;

use Hypervel\ClickHouse\Query\Extremes;
use Hypervel\ClickHouse\Query\Progress;
use Hypervel\ClickHouse\Query\Summary;
use Hypervel\Contracts\Container\Transient;
use stdClass;

readonly class QueryCompleted implements Transient
{
    /**
     * Capture completed query metadata without retaining its connection or payload.
     *
     * @param 'read'|'write' $readWriteType
     * @param list<string> $settingNames
     * @param ?bool $waitedForInsert whether insertion completed before acknowledgement; null for other operations
     */
    public function __construct(
        public string $queryId,
        public ?string $connectionName,
        public string $endpoint,
        public string $readWriteType,
        public Summary $summary,
        public Progress $progress,
        public ?stdClass $totals,
        public ?Extremes $extremes,
        public ?int $rowsBeforeLimitAtLeast,
        public array $settingNames,
        public ?string $format,
        public ?string $serverDisplayName,
        public ?string $timezone,
        public ?bool $waitedForInsert = null,
    ) {
    }
}
