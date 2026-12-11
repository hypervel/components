<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Schema\Metadata;

use Hypervel\Contracts\Container\Transient;

readonly class ProjectionInfo implements Transient
{
    /**
     * Retain the native projection query and storage settings.
     *
     * @param list<string> $sortingKey
     * @param array<string, string> $settings
     */
    public function __construct(
        public string $name,
        public string $type,
        public array $sortingKey,
        public string $query,
        public array $settings,
    ) {
    }
}
