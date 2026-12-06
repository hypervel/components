<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Attributes;

use Attribute;

use function array_values;
use function is_array;

#[Attribute(Attribute::TARGET_CLASS)]
class Fillable
{
    /**
     * @var array<int, string>
     */
    public array $columns;

    /**
     * Create a new attribute instance.
     *
     * @param array<int, string>|string ...$columns
     */
    public function __construct(array|string ...$columns)
    {
        // A named argument keeps its name as the key, as in #[Fillable(columns: [...])].
        $columns = array_values($columns);

        $this->columns = is_array($columns[0] ?? null) ? $columns[0] : $columns;
    }
}
