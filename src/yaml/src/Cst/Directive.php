<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Cst;

use Hypervel\Yaml\Enums\TokenType;

class Directive extends Token
{
    /**
     * Create a directive token.
     */
    public function __construct(int $offset, public string $source)
    {
        parent::__construct(TokenType::Directive, $offset);
    }

    /**
     * Return the directive's source.
     */
    public function toSource(): string
    {
        return $this->source;
    }
}
