<?php

declare(strict_types=1);

namespace Hypervel\Support\DataObjects;

interface KeyMapper
{
    /**
     * Map a property name to its external key.
     */
    public function map(string $name): string;
}
