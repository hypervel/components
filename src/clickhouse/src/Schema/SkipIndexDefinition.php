<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Schema;

use Hypervel\Support\Fluent;
use InvalidArgumentException;

/**
 * @extends Fluent<string, mixed>
 */
class SkipIndexDefinition extends Fluent
{
    /**
     * Set the number of data granules represented by each index entry.
     */
    public function granularity(int $value): static
    {
        if ($value < 1) {
            throw new InvalidArgumentException('A data-skipping index granularity must be greater than zero.');
        }

        return $this->set('granularity', $value);
    }
}
