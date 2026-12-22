<?php

declare(strict_types=1);

namespace Hypervel\Data\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
class RedirectToRoute
{
    /**
     * Create a new attribute instance.
     */
    public function __construct(
        public string $route
    ) {
    }
}
