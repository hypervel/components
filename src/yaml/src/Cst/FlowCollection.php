<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Cst;

use Hypervel\Yaml\Enums\TokenType;

class FlowCollection extends Collection
{
    /** @var list<SourceToken> */
    public array $end = [];

    /**
     * Create a flow collection with its opening delimiter.
     */
    public function __construct(int $offset, int $indent, public SourceToken $start)
    {
        parent::__construct(TokenType::FlowCollection, $offset, $indent);
    }

    /**
     * Reconstruct the flow collection and its trailing source.
     */
    public function toSource(): string
    {
        $source = $this->start->source . $this->itemsToSource();

        foreach ($this->end as $token) {
            $source .= $token->source;
        }

        return $source;
    }
}
