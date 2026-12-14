<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\SelectionConfiguration;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\Support\Str;

use function array_values;
use function in_array;

class OperationSelector
{
    /**
     * Validate every declared selector before narrowing the operation set.
     *
     * @param list<OperationMetadata> $operations
     * @return list<OperationMetadata>
     */
    public function select(array $operations, SelectionConfiguration $configuration): array
    {
        $this->validate($operations, $configuration);

        $selected = [];

        foreach ($operations as $operation) {
            if (! $this->matches($operation, $configuration)) {
                continue;
            }

            $selected[] = $operation;
        }

        return $selected;
    }

    /**
     * Reject stale selectors independently of other inclusion or exclusion rules.
     *
     * @param list<OperationMetadata> $operations
     */
    private function validate(array $operations, SelectionConfiguration $configuration): void
    {
        $available = [];

        foreach ($operations as $operation) {
            foreach (['operation', 'tag', 'method', 'path', 'source'] as $kind) {
                foreach ($this->values($operation, $kind) as $value) {
                    $available[$kind][$value] = $value;
                }
            }
        }

        foreach ([$configuration->includes, $configuration->excludes] as $filters) {
            foreach ($filters as $kind => $selectors) {
                $values = array_values($available[$kind] ?? []);

                foreach ($selectors as $selector) {
                    if ($this->matchesValue($kind, [$selector], $values)) {
                        continue;
                    }

                    throw InvalidDefinitionException::withSuggestions(
                        "The {$kind} selector [{$selector}] in [{$configuration->definition}] matches no operation.",
                        $selector,
                        $values,
                    );
                }
            }
        }

        foreach ([$configuration->includedExtensions, $configuration->excludedExtensions] as $extensions) {
            foreach ($extensions as $name => $values) {
                foreach ($values as $expected) {
                    foreach ($operations as $operation) {
                        if (isset($operation->extensions[$name]) && $operation->extensions[$name]->equals($expected)) {
                            continue 2;
                        }
                    }

                    $names = [];

                    foreach ($operations as $operation) {
                        foreach ($operation->extensions as $key => $node) {
                            $names[$key] = $key;
                        }
                    }

                    $selector = $name . ' = ' . $expected->describe();
                    throw InvalidDefinitionException::withSuggestions(
                        "The extension/value selector [{$selector}] in [{$configuration->definition}] matches no operation.",
                        $selector,
                        array_values($names),
                    );
                }
            }
        }
    }

    /**
     * Intersect inclusion groups and apply exclusions before user predicates.
     */
    private function matches(OperationMetadata $operation, SelectionConfiguration $configuration): bool
    {
        if ($configuration->excludeDeprecated && $operation->deprecated) {
            return false;
        }

        foreach ($configuration->includes as $kind => $selectors) {
            if ($selectors !== [] && ! $this->matchesValue($kind, $selectors, $this->values($operation, $kind))) {
                return false;
            }
        }

        foreach ($configuration->excludes as $kind => $selectors) {
            if ($this->matchesValue($kind, $selectors, $this->values($operation, $kind))) {
                return false;
            }
        }

        foreach ($configuration->includedExtensions as $name => $values) {
            if (! $this->matchesExtension($operation->extensions[$name] ?? null, $values)) {
                return false;
            }
        }

        foreach ($configuration->excludedExtensions as $name => $values) {
            if ($this->matchesExtension($operation->extensions[$name] ?? null, $values)) {
                return false;
            }
        }

        foreach ($configuration->predicates as $predicate) {
            if (! $predicate($operation)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Return the operation's values for one selector category.
     *
     * @param 'method'|'operation'|'path'|'source'|'tag' $kind
     * @return list<string>
     */
    private function values(OperationMetadata $operation, string $kind): array
    {
        return match ($kind) {
            'operation' => [$operation->id()],
            'tag' => $operation->tags,
            'method' => [$operation->method],
            'path' => [$operation->path],
            'source' => [$operation->source],
        };
    }

    /**
     * Match exact names or Laravel-style operation and path wildcards.
     *
     * @param list<string> $selectors
     * @param list<string> $values
     */
    private function matchesValue(string $kind, array $selectors, array $values): bool
    {
        foreach ($values as $value) {
            if (in_array($kind, ['operation', 'path'], true) ? Str::is($selectors, $value) : in_array($value, $selectors, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Match extension values without coercing scalar or container kinds.
     *
     * @param list<SourceNode> $expected
     */
    private function matchesExtension(?SourceNode $value, array $expected): bool
    {
        if ($value === null) {
            return false;
        }

        foreach ($expected as $candidate) {
            if ($value->equals($candidate)) {
                return true;
            }
        }

        return false;
    }
}
