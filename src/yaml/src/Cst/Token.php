<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Cst;

use Hypervel\Yaml\Enums\TokenType;

abstract class Token
{
    /**
     * Create a new concrete syntax token.
     */
    public function __construct(public readonly TokenType $type, public int $offset)
    {
    }

    /**
     * Reconstruct the token's source without validating its syntax.
     */
    abstract public function toSource(): string;
}
