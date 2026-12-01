<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Cst;

use Hypervel\Yaml\Cst\Concerns\InteractsWithItems;
use Hypervel\Yaml\Enums\TokenType;

class Document extends Token
{
    use InteractsWithItems;

    /** @var list<SourceToken> */
    public array $start = [];

    public ?Token $value = null;

    /** @var list<SourceToken> */
    public array $end = [];

    /**
     * Create a document token.
     */
    public function __construct(int $offset)
    {
        parent::__construct(TokenType::Document, $offset);
    }

    /**
     * Reconstruct the document and its surrounding source.
     */
    public function toSource(): string
    {
        $source = '';

        foreach ($this->start as $token) {
            $source .= $token->source;
        }

        $source .= $this->value?->toSource() ?? '';

        foreach ($this->end as $token) {
            $source .= $token->source;
        }

        return $source;
    }
}
