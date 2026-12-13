<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

readonly class Summary
{
    /**
     * Capture the server's query counters without inferring unavailable write counts.
     */
    public function __construct(
        public int $readRows = 0,
        public int $readBytes = 0,
        public int $writtenRows = 0,
        public int $writtenBytes = 0,
        public int $totalRowsToRead = 0,
        public int $resultRows = 0,
        public int $resultBytes = 0,
        public int $elapsedNanoseconds = 0,
        public int $memoryUsage = 0,
    ) {
    }
}
