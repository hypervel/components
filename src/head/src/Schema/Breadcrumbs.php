<?php

declare(strict_types=1);

namespace Hypervel\Head\Schema;

use Hypervel\Head\SchemaType;

use function count;

#[SchemaType('BreadcrumbList')]
class Breadcrumbs extends SchemaObject
{
    /** @var array<int, array{'@type': string, position: int, name: string, item: string}> */
    protected array $items = [];

    /**
     * Append a breadcrumb item.
     */
    public function item(string $name, string $url): static
    {
        $item = [
            '@type' => 'ListItem',
            'position' => count($this->items) + 1,
            'name' => $name,
            'item' => $url,
        ];

        // Appending while the properties share the list would copy it, so release it first. Items are plain data and skip set().
        $this->properties['itemListElement'] = null;
        $this->items[] = $item;
        $this->properties['itemListElement'] = $this->items;

        return $this;
    }

    /**
     * Append breadcrumb items in order.
     *
     * @param array<int|string, string> $items breadcrumb names keyed to their URLs
     */
    public function items(array $items): static
    {
        foreach ($items as $name => $url) {
            $this->item((string) $name, $url);
        }

        return $this;
    }
}
