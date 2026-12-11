<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Schema\Metadata;

use Hypervel\ClickHouse\Types\Type;
use Hypervel\Contracts\Container\Transient;

readonly class DictionaryInfo implements Transient
{
    /**
     * Retain declared types and the server's current dictionary load state.
     *
     * @param array<string, Type> $keys
     * @param array<string, Type> $attributes
     */
    public function __construct(
        public string $database,
        public string $name,
        public string $uuid,
        public string $status,
        public string $type,
        public array $keys,
        public array $attributes,
        public string $source,
        public string $lifetimeMin,
        public string $lifetimeMax,
        public string $bytesAllocated,
        public string $hierarchicalIndexBytesAllocated,
        public string $queryCount,
        public float $hitRate,
        public float $foundRate,
        public string $elementCount,
        public float $loadFactor,
        public string $loadingStartTime,
        public string $lastSuccessfulUpdateTime,
        public string $errorCount,
        public float $loadingDuration,
        public string $lastException,
        public string $comment,
    ) {
    }
}
