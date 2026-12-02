<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Cst;

use Hypervel\Yaml\Enums\TokenType;

class DocumentEnd extends Token
{
    /** @var list<SourceToken> */
    public array $end = [];

    /**
     * Create a document-end marker.
     */
    public function __construct(int $offset, public string $source)
    {
        parent::__construct(TokenType::DocumentEnd, $offset);
    }

    /**
     * Reconstruct the marker and its trailing source.
     */
    public function toSource(): string
    {
        $source = $this->source;

        foreach ($this->end as $token) {
            $source .= $token->source;
        }

        return $source;
    }
}
