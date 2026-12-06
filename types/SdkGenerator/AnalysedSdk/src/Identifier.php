<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk;

class Identifier
{
    /**
     * Keep an application identifier independent of the provider's string representation.
     */
    public function __construct(public readonly string $value)
    {
    }

    /**
     * Create an identifier from a wire string.
     */
    public static function fromString(string $value): self
    {
        return new self($value);
    }

    /**
     * Return the provider's identifier representation.
     */
    public function toString(): string
    {
        return $this->value;
    }
}
