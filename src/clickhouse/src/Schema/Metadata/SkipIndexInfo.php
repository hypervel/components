<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Schema\Metadata;

use Hypervel\Contracts\Container\Transient;

readonly class SkipIndexInfo implements Transient
{
    /**
     * Retain the native definition and exact storage counters.
     */
    public function __construct(
        public string $name,
        public string $type,
        public string $typeFull,
        public string $expression,
        public string $creation,
        public string $granularity,
        public string $compressedBytes,
        public string $uncompressedBytes,
        public string $marksBytes,
    ) {
    }
}
