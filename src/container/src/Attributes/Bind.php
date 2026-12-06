<?php

declare(strict_types=1);

namespace Hypervel\Container\Attributes;

use Attribute;
use InvalidArgumentException;
use UnitEnum;

use function array_filter;
use function array_map;
use function Hypervel\Support\enum_value;
use function is_array;

#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
class Bind
{
    /**
     * The concrete class to bind to.
     *
     * @var class-string
     */
    public string $concrete;

    /**
     * The environments the binding should apply for.
     *
     * @var array<int, string>
     */
    public array $environments = [];

    /**
     * Create a new attribute instance.
     *
     * @param class-string $concrete
     * @param non-empty-array<int, non-empty-string|UnitEnum>|non-empty-string|UnitEnum $environments
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        string $concrete,
        string|array|UnitEnum $environments = ['*'],
    ) {
        $environments = array_filter(is_array($environments) ? $environments : [$environments]);

        if ($environments === []) {
            throw new InvalidArgumentException('The environment property must be set and cannot be empty.');
        }

        $this->concrete = $concrete;

        $this->environments = array_map(
            fn ($environment) => enum_value($environment),
            $environments,
        );
    }
}
