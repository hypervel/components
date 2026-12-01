<?php

declare(strict_types=1);

namespace Hypervel\Yaml;

readonly class Position
{
    /**
     * Create a new source position.
     */
    public function __construct(
        public int $line,
        public int $column,
        public int $utf16Column,
    ) {
    }
}
