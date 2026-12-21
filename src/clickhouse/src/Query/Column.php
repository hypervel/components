<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use Hypervel\ClickHouse\Types\Type;

readonly class Column
{
    /**
     * Capture an output column's name and declared server type.
     */
    public function __construct(
        public string $name,
        public Type $type,
    ) {
    }
}
