<?php

declare(strict_types=1);

namespace Hypervel\Ai;

use Hypervel\JsonSchema\Types\ObjectType;
use Hypervel\JsonSchema\Types\Type;
use Override;

use function in_array;
use function is_array;

class ObjectSchema extends Schema
{
    /**
     * Create a new output schema.
     *
     * @param array<array-key, Type> $schema
     */
    public function __construct(
        array $schema,
        string $name = 'schema_definition',
        bool $strict = false
    ) {
        parent::__construct(
            schema: (new ObjectType($schema))->withoutAdditionalProperties(),
            name: $name,
            strict: $strict
        );
    }

    /**
     * Get the array representation of the schema with additional properties disabled on all nested objects.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function toSchema(): array
    {
        return static::disableAdditionalProperties(parent::toSchema());
    }

    /**
     * Recursively set "additionalProperties" to false on all object nodes.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    protected static function disableAdditionalProperties(array $schema): array
    {
        $type = $schema['type'] ?? null;

        if ($type === 'object' || (is_array($type) && in_array('object', $type, true))) {
            $schema['additionalProperties'] = false;

            if (isset($schema['properties'])) {
                foreach ($schema['properties'] as &$property) {
                    if (is_array($property)) {
                        $property = static::disableAdditionalProperties($property);
                    }
                }
                unset($property);
            }
        }

        if (is_array($schema['items'] ?? null)) {
            $schema['items'] = static::disableAdditionalProperties($schema['items']);
        }

        foreach ($schema['anyOf'] ?? [] as $key => $branch) {
            if (is_array($branch)) {
                $schema['anyOf'][$key] = static::disableAdditionalProperties($branch);
            }
        }

        return $schema;
    }

    /**
     * Get the schema type.
     */
    public function schemaType(): string
    {
        return 'object';
    }
}
