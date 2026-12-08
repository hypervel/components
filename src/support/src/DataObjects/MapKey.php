<?php

declare(strict_types=1);

namespace Hypervel\Support\DataObjects;

use Attribute;

// Promoted constructor parameters copy their attributes onto the property,
// so the property target keeps reflection on either side instantiable.
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
class MapKey
{
    /**
     * Create a new property key attribute.
     */
    public function __construct(
        public readonly ?string $key = null,
        public readonly ?string $input = null,
        public readonly ?string $output = null,
    ) {
    }
}
