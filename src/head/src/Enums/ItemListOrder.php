<?php

declare(strict_types=1);

namespace Hypervel\Head\Enums;

enum ItemListOrder: string
{
    case Ascending = 'ItemListOrderAscending';
    case Descending = 'ItemListOrderDescending';
    case Unordered = 'ItemListUnordered';

    /**
     * Get the schema.org item list order URL.
     */
    public function url(): string
    {
        return 'https://schema.org/' . $this->value;
    }
}
