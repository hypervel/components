<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Cst;

use Hypervel\Yaml\Enums\TokenType;

class ErrorToken extends Token
{
    /**
     * Create a syntax error with its unconsumed source.
     */
    public function __construct(int $offset, public string $source, public string $message)
    {
        parent::__construct(TokenType::Error, $offset);
    }

    /**
     * Return the source associated with the error.
     */
    public function toSource(): string
    {
        return $this->source;
    }
}
