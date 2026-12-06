<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use InvalidArgumentException;

use function array_values;

readonly class ResourcePath
{
    /**
     * Retain semantic resource labels before PHP naming.
     *
     * @param non-empty-list<string> $segments
     */
    private function __construct(public array $segments)
    {
    }

    /**
     * Describe a resource hierarchy using literal labels.
     */
    public static function make(string ...$segments): self
    {
        if ($segments === []) {
            throw new InvalidArgumentException('A resource path needs at least one segment.');
        }

        return new self(array_values($segments));
    }
}
