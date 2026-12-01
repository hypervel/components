<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Cst;

use Hypervel\Yaml\Enums\TokenType;

abstract class Collection extends Token
{
    /**
     * Create a concrete syntax collection.
     *
     * @param list<CollectionItem> $items
     */
    public function __construct(TokenType $type, int $offset, public int $indent, public array $items = [])
    {
        parent::__construct($type, $offset);
    }

    /**
     * Reconstruct the collection's items in source order.
     */
    protected function itemsToSource(): string
    {
        $source = '';

        foreach ($this->items as $item) {
            $source .= $item->toSource();
        }

        return $source;
    }
}
