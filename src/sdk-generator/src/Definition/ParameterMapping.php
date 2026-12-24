<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use stdClass;

use function in_array;
use function serialize;
use function strtolower;

/**
 * @phpstan-import-type SourceValue from SourceNode
 * @phpstan-type ParameterValue null|array<array-key, SourceValue>|scalar|stdClass
 */
class ParameterMapping
{
    /** @var list<array{name: string, in: ?string, action: 'exclude'|'required'}|array{name: string, in: ?string, action: 'fixed', value: ParameterValue}> */
    private array $parameters = [];

    /**
     * Configure generated inputs without changing their source declarations.
     */
    public static function make(): self
    {
        return new self;
    }

    /**
     * Fix a wire parameter, qualifying its location when its name is ambiguous.
     *
     * @param ParameterValue $value
     */
    public function fixed(string $name, array|stdClass|string|int|float|bool|null $value, ?string $in = null): static
    {
        $this->parameters[] = ['name' => $name, 'in' => $in, 'action' => 'fixed', 'value' => $value];

        return $this;
    }

    /**
     * Omit a declared parameter from the generated input and request.
     */
    public function exclude(string $name, ?string $in = null): static
    {
        $this->parameters[] = ['name' => $name, 'in' => $in, 'action' => 'exclude'];

        return $this;
    }

    /**
     * Require a declared parameter for this request representation.
     */
    public function required(string $name, ?string $in = null): static
    {
        $this->parameters[] = ['name' => $name, 'in' => $in, 'action' => 'required'];

        return $this;
    }

    /**
     * Freeze bindings and wire literals before reading source parameters.
     */
    public function freeze(string $definition): ParameterConfiguration
    {
        $parameters = [];
        $seen = [];

        foreach ($this->parameters as $parameter) {
            if ($parameter['in'] !== null && ! in_array($parameter['in'], ['path', 'query', 'header', 'cookie'], true)) {
                throw new InvalidDefinitionException("Invalid parameter location [{$parameter['in']}] in [{$definition}].");
            }

            $name = $parameter['in'] === 'header' ? strtolower($parameter['name']) : $parameter['name'];
            $key = serialize([$parameter['in'], $name]);

            if (isset($seen[$key])) {
                throw new InvalidDefinitionException("Duplicate parameter binding [{$parameter['name']}] in [{$definition}].");
            }

            $seen[$key] = true;
            $parameters[] = [
                'name' => $parameter['name'],
                'in' => $parameter['in'],
                'action' => $parameter['action'],
                'value' => $parameter['action'] === 'fixed'
                    ? SourceNode::from($parameter['value'], new SourcePointer($definition, 'parameters', $definition))
                    : null,
            ];
        }

        return new ParameterConfiguration($parameters);
    }
}
