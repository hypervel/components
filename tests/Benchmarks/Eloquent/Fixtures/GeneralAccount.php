<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Eloquent\Fixtures;

class GeneralAccount extends Account
{
    /**
     * Get an attribute array of all arrayable values.
     */
    protected function getArrayableItems(array $values): array
    {
        return parent::getArrayableItems($values);
    }
}
