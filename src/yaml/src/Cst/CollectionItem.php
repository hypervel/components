<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Cst;

use Hypervel\Yaml\Cst\Concerns\InteractsWithItems;

class CollectionItem
{
    use InteractsWithItems;

    /**
     * Create a collection item with its key, value, and surrounding source.
     *
     * @param list<SourceToken> $start
     * @param null|list<SourceToken> $separator null denotes an item without a key or value separator
     */
    public function __construct(
        public array $start = [],
        public ?Token $key = null,
        public ?array $separator = null,
        public ?Token $value = null,
        public bool $explicitKey = false,
    ) {
    }

    /**
     * Reconstruct the item's source without validating its syntax.
     */
    public function toSource(): string
    {
        $source = '';

        foreach ($this->start as $token) {
            $source .= $token->source;
        }

        $source .= $this->key?->toSource() ?? '';

        foreach ($this->separator ?? [] as $token) {
            $source .= $token->source;
        }

        return $source . ($this->value?->toSource() ?? '');
    }
}
