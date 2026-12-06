<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\VariantConfiguration;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\Concerns\SelectsQualifiedRules;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;

use function array_column;
use function array_values;
use function ksort;

class VariantSelector
{
    use SelectsQualifiedRules;

    /**
     * Track named variants for one generation run.
     *
     * @param list<array{operation: string, source: ?string, value: VariantConfiguration}> $rules
     */
    public function __construct(private readonly string $definition, private readonly array $rules)
    {
    }

    /**
     * Select every named variant, preferring its source-qualified definition.
     *
     * @return list<VariantConfiguration>
     */
    public function select(OperationMetadata $operation): array
    {
        $selected = [];

        foreach ($this->matchingRules('variant', $this->rules, $operation->id(), $operation->source) as $rule) {
            $name = $rule['value']->name;

            if (! isset($selected[$name]) || $rule['source'] !== null) {
                $selected[$name] = $rule;
            }
        }

        ksort($selected, SORT_STRING);

        return array_values(array_column($selected, 'value'));
    }

    /**
     * Reject variants whose operation or source no longer matches.
     */
    public function validate(): void
    {
        foreach ($this->rules as $index => $rule) {
            if (isset($this->matched['variant'][$index])) {
                continue;
            }

            $qualification = $rule['source'] === null ? '' : " for source [{$rule['source']}]";

            throw InvalidDefinitionException::withSuggestions(
                "Variant [{$rule['value']->name}] for [{$rule['operation']}]{$qualification} in [{$this->definition}] matches no selected operation.",
                $rule['operation'],
                $this->availableNames('variant'),
            );
        }
    }
}
