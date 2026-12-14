<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Attributes;

use Attribute;

use function array_values;
use function is_array;

#[Attribute(Attribute::TARGET_CLASS)]
class Touches
{
    /**
     * @var array<int, string>
     */
    public array $relations;

    /**
     * Create a new attribute instance.
     *
     * @param array<int, string>|string ...$relations
     */
    public function __construct(array|string ...$relations)
    {
        // A named argument keeps its name as the key, as in #[Touches(relations: [...])].
        $relations = array_values($relations);

        $this->relations = is_array($relations[0] ?? null) ? $relations[0] : $relations;
    }
}
