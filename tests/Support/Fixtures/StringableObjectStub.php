<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support\Fixtures;

class StringableObjectStub
{
    public function __construct(private string $value)
    {
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
