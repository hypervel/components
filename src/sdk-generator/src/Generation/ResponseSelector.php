<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\ResponseConfiguration;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\Concerns\SelectsQualifiedRules;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function array_filter;
use function array_keys;
use function array_map;
use function ksort;
use function str_starts_with;

class ResponseSelector
{
    use SelectsQualifiedRules;

    /**
     * Track response policies for one generation run.
     *
     * @param list<array{operation: string, source: ?string, value: ResponseConfiguration}> $rules
     */
    public function __construct(
        private readonly string $definition,
        private readonly ?ResponseConfiguration $default,
        private readonly array $rules,
    ) {
    }

    /**
     * Prefer a source-qualified override while counting every matching rule.
     */
    public function select(OperationMetadata $operation): ?ResponseConfiguration
    {
        $selected = $this->selectRule('response', $this->rules, $operation->id(), $operation->source);

        return $selected['value'] ?? $this->default;
    }

    /**
     * Select declared responses without inventing an undescribed success.
     *
     * @param array<array-key, SourceTarget> $declarations
     * @return array<array-key, SourceTarget>
     */
    public function statuses(OperationMetadata $operation, array $declarations, ?ResponseConfiguration $mapping): array
    {
        if ($mapping === null || $mapping->statuses === []) {
            return array_filter(
                $declarations,
                static fn (int|string $status): bool => $status === 'default' || str_starts_with((string) $status, '2'),
                ARRAY_FILTER_USE_KEY,
            );
        }

        $selected = [];

        foreach ($mapping->statuses as $status) {
            if (! isset($declarations[$status])) {
                throw InvalidDefinitionException::withSuggestions(
                    "Response status [{$status}] for [{$operation->id()}] in [{$this->definition}] is not declared at [{$operation->rawSource->node->location}].",
                    $status,
                    array_map(strval(...), array_keys($declarations)),
                );
            }

            if (str_starts_with($status, '1')) {
                throw new InvalidDefinitionException("Response status [{$status}] for [{$operation->id()}] in [{$this->definition}] is interim and consumed by the transport; select final responses instead.");
            }

            $selected[$status] = $declarations[$status];
        }

        ksort($selected, SORT_STRING);

        return $selected;
    }

    /**
     * Reject unmatched overrides after visiting selected operations.
     */
    public function validate(): void
    {
        foreach ($this->rules as $index => $rule) {
            if (isset($this->matched['response'][$index])) {
                continue;
            }

            $qualification = $rule['source'] === null ? '' : " for source [{$rule['source']}]";

            throw InvalidDefinitionException::withSuggestions(
                "Response rule [{$rule['operation']}]{$qualification} in [{$this->definition}] matches no selected operation.",
                $rule['operation'],
                $this->availableNames('response'),
            );
        }
    }
}
