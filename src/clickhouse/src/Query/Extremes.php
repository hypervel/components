<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use stdClass;

readonly class Extremes
{
    /**
     * Capture the server's per-column minimum and maximum rows.
     */
    public function __construct(
        public stdClass $min,
        public stdClass $max,
    ) {
    }
}
