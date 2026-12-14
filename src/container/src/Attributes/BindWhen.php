<?php

declare(strict_types=1);

namespace Hypervel\Container\Attributes;

use Attribute;
use Closure;
use Hypervel\Contracts\Container\Container;

/**
 * Define a binding selected by a boot-stable condition.
 *
 * A matching condition becomes a normal worker-lifetime container binding.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
class BindWhen
{
    /**
     * Create a new attribute instance.
     *
     * @param class-string $concrete
     * @param Closure(Container): bool $condition the condition that determines if the binding should apply
     */
    public function __construct(
        public string $concrete,
        public Closure $condition,
    ) {
    }
}
