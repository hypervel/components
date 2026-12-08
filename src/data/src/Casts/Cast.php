<?php

declare(strict_types=1);

namespace Hypervel\Data\Casts;

use Hypervel\Data\Contracts\BaseData;
use Hypervel\Data\Support\Creation\CreationContext;
use Hypervel\Data\Support\DataProperty;

interface Cast
{
    /**
     * Cast a property value.
     *
     * @param array<string, mixed> $properties the object's declared property values, keyed by property name
     * @param CreationContext<BaseData> $context
     */
    public function cast(
        DataProperty $property,
        mixed $value,
        array $properties,
        CreationContext $context,
    ): mixed;
}
