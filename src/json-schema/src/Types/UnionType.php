<?php

declare(strict_types=1);

namespace Hypervel\JsonSchema\Types;

use InvalidArgumentException;

use function array_unique;
use function array_values;
use function in_array;
use function is_string;

class UnionType extends Type
{
    /**
     * The JSON Schema primitive type names a union may be composed of.
     *
     * @var array<int, string>
     */
    public const array SUPPORTED = ['string', 'integer', 'number', 'boolean', 'object', 'array'];

    /**
     * The union's member type names.
     *
     * @var array<int, string>
     */
    protected array $types;

    /**
     * Create a new union type instance.
     *
     * @param array<int, string> $types
     *
     * @throws InvalidArgumentException
     */
    public function __construct(array $types)
    {
        $names = [];

        foreach ($types as $name) {
            if (! is_string($name)) {
                throw new InvalidArgumentException('Every JSON Schema union member must be a string.');
            }

            if ($name === 'null') {
                $this->nullable();

                continue;
            }

            if (! in_array($name, self::SUPPORTED, true)) {
                throw new InvalidArgumentException("Unsupported JSON Schema type [{$name}] in a multi-type union.");
            }

            $names[] = $name;
        }

        $this->types = array_values(array_unique($names));
    }

    /**
     * Get the union's member type names.
     *
     * @return array<int, string>
     */
    public function types(): array
    {
        return $this->types;
    }

    /**
     * Set the type's default value.
     */
    public function default(mixed $value): static
    {
        return $this->setDefault($value);
    }
}
