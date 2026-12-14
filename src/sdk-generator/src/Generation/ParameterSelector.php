<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\ParameterConfiguration;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\Concerns\SelectsQualifiedRules;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\Parameter;
use Hypervel\SdkGenerator\OpenApi\SourceNode;

use function array_key_first;
use function count;
use function in_array;
use function strcasecmp;

class ParameterSelector
{
    use SelectsQualifiedRules;

    /**
     * Track parameter policies for one generation run.
     *
     * @param list<array{operation: string, source: ?string, value: ParameterConfiguration}> $rules
     */
    public function __construct(private readonly string $definition, private readonly array $rules)
    {
    }

    /**
     * Prefer a source-qualified override while counting every matching rule.
     */
    public function select(OperationMetadata $operation): ?ParameterConfiguration
    {
        $selected = $this->selectRule('parameters', $this->rules, $operation->id(), $operation->source);

        return $selected['value'] ?? null;
    }

    /**
     * Apply input policies before compiling retained parameter schemas.
     *
     * @param list<Parameter> $parameters
     * @return array{list<Parameter>, array<int, SourceNode>}
     */
    public function apply(OperationMetadata $operation, ?ParameterConfiguration $mapping, array $parameters): array
    {
        $bindings = [];

        foreach ($mapping->bindings ?? [] as $binding) {
            $matches = [];

            foreach ($parameters as $index => $parameter) {
                if (! in_array($parameter->location, ['path', 'query', 'header', 'cookie'], true)
                    || ($binding['in'] !== null && $parameter->location !== $binding['in'])) {
                    continue;
                }

                $matchesName = $parameter->location === 'header'
                    ? strcasecmp($parameter->name, $binding['name']) === 0
                    : $parameter->name === $binding['name'];

                if ($matchesName) {
                    $matches[$index] = $parameter;
                }
            }

            $context = "Parameter [{$binding['name']}] for [{$operation->id()}] in [{$this->definition}]";

            if ($matches === []) {
                throw new InvalidDefinitionException("{$context} matches no declared path, query, header or cookie parameter at [{$operation->rawSource->node->location}].");
            }

            if (count($matches) !== 1) {
                throw new InvalidDefinitionException("{$context} is ambiguous; specify its [in] location.");
            }

            $index = array_key_first($matches);

            if (isset($bindings[$index])) {
                throw new InvalidDefinitionException("{$context} configures the same wire parameter more than once.");
            }

            if ($binding['action'] === 'exclude' && $matches[$index]->location === 'path') {
                throw new InvalidDefinitionException("{$context} cannot exclude a path parameter.");
            }

            $bindings[$index] = $binding;
        }

        $selected = [];
        $fixed = [];

        foreach ($parameters as $index => $parameter) {
            $binding = $bindings[$index] ?? null;

            if (($binding['action'] ?? null) === 'exclude') {
                continue;
            }

            if (($binding['action'] ?? null) === 'required') {
                $parameter = $parameter->requiringValue();
            }

            if (($binding['value'] ?? null) !== null) {
                $fixed[count($selected)] = $binding['value'];
            }

            $selected[] = $parameter;
        }

        return [$selected, $fixed];
    }

    /**
     * Reject unmatched overrides after visiting selected operations.
     */
    public function validate(): void
    {
        foreach ($this->rules as $index => $rule) {
            if (isset($this->matched['parameters'][$index])) {
                continue;
            }

            $qualification = $rule['source'] === null ? '' : " for source [{$rule['source']}]";

            throw InvalidDefinitionException::withSuggestions(
                "Parameter rule [{$rule['operation']}]{$qualification} in [{$this->definition}] matches no selected operation.",
                $rule['operation'],
                $this->availableNames('parameters'),
            );
        }
    }
}
