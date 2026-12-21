<?php

declare(strict_types=1);

namespace Hypervel\Scout\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
class SearchUsing
{
    /**
     * Create a new attribute instance.
     *
     * @param array<int|string, string> $fields
     */
    public function __construct(public readonly array $fields)
    {
    }
}
