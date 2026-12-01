<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

/**
 * Declare the output fields for each allowed concrete type of a morph-to relation.
 */
final readonly class MorphProjection
{
    /**
     * @param array<class-string<Model>, array> $types
     */
    public function __construct(public array $types)
    {
    }
}
