<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Cst;

use Hypervel\Yaml\Enums\TokenType;

class SourceToken extends Token
{
    /**
     * Create a token for a source lexeme.
     */
    public function __construct(TokenType $type, int $offset, public int $indent, public string $source)
    {
        parent::__construct($type, $offset);
    }

    /**
     * Return the retained source lexeme.
     */
    public function toSource(): string
    {
        return $this->source;
    }
}
