<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

readonly class Progress
{
    /**
     * Capture cumulative counters from the latest query progress.
     */
    public function __construct(
        public int $readRows = 0,
        public int $readBytes = 0,
        public int $totalRowsToRead = 0,
        public int $writtenRows = 0,
        public int $writtenBytes = 0,
        public int $elapsedNanoseconds = 0,
    ) {
    }
}
