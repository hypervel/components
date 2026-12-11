<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Schema\Metadata;

use Hypervel\Contracts\Container\Transient;

readonly class TableInfo implements Transient
{
    /**
     * Retain native storage metadata without reducing keys or numeric precision.
     *
     * @param array<string, bool|float|int|string> $settings
     * @param list<ColumnInfo> $columns
     * @param list<SkipIndexInfo> $skipIndexes
     * @param list<ProjectionInfo> $projections
     */
    public function __construct(
        public string $database,
        public string $name,
        public string $engine,
        public string $engineFull,
        public string $sortingKey,
        public string $primaryKey,
        public string $partitionKey,
        public string $samplingKey,
        public string $uniqueKey,
        public string $createTableQuery,
        public string $comment,
        public string $storagePolicy,
        public ?string $totalRows,
        public ?string $totalBytes,
        public ?string $totalBytesUncompressed,
        public ?string $ttl,
        public array $settings,
        public array $columns,
        public array $skipIndexes,
        public array $projections,
    ) {
    }
}
