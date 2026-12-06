<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server\Annotations;

use Attribute;
use InvalidArgumentException;

use function var_export;

#[Attribute(Attribute::TARGET_CLASS)]
class Priority extends Annotation
{
    /**
     * Create a priority annotation.
     */
    public function __construct(public float $value)
    {
        if (! ($value >= 0.0 && $value <= 1.0)) {
            throw new InvalidArgumentException(
                'Priority must be between 0.0 and 1.0, got ' . var_export($value, true)
            );
        }
    }

    /**
     * Get the annotation key.
     */
    public function key(): string
    {
        return 'priority';
    }
}
