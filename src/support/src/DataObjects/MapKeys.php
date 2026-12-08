<?php

declare(strict_types=1);

namespace Hypervel\Support\DataObjects;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
class MapKeys
{
    /**
     * Create a new key mapping attribute.
     *
     * A direction left null uses the mapper given for both, or keeps property names.
     */
    public function __construct(
        public readonly ?KeyMapper $keys = null,
        public readonly ?KeyMapper $input = null,
        public readonly ?KeyMapper $output = null,
    ) {
    }
}
