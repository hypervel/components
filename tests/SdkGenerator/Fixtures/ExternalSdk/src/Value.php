<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\ExternalSdk;

class Value
{
    /**
     * Hold a handwritten SDK value.
     */
    public function __construct(public readonly string $value)
    {
    }

    /**
     * Create the value from its wire representation.
     */
    public static function fromString(string $value): self
    {
        return new self($value);
    }

    /**
     * Return the wire representation.
     */
    public function toString(): string
    {
        return $this->value;
    }
}
