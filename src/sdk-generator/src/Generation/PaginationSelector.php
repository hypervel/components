<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\PaginationConfiguration;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledOperation;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledPagination;
use Hypervel\Support\Str;

use function array_any;
use function array_keys;
use function array_last;
use function array_map;
use function is_string;
use function ksort;
use function serialize;
use function sort;
use function str_contains;
use function strcmp;

class PaginationSelector
{
    /** @var array<int, true> */
    private array $matched = [];

    /** @var array<array-key, true> */
    private array $available = [];

    /** @var array<string, true> */
    private array $skipped = [];

    /**
     * Track pagination rules across all sources in one generation.
     *
     * @param list<array{operation: string, source: ?string, value: PaginationConfiguration}> $rules
     */
    public function __construct(
        private readonly string $definition,
        private readonly array $rules,
    ) {
    }

    /**
     * Prefer exact and source-qualified rules without consuming rejected type policies.
     */
    public function select(CompiledOperation $operation, PaginationCompiler $compiler): ?CompiledPagination
    {
        $identifier = $operation->source->id();
        $this->available[$identifier] = true;
        $candidates = [];
        $qualifiedExact = array_any($this->rules, static fn (array $rule): bool => $rule['operation'] === $identifier && $rule['source'] === $operation->source->source);

        foreach ($this->rules as $index => $rule) {
            $selector = $rule['operation'];

            if (($rule['source'] !== null && $rule['source'] !== $operation->source->source) || ! Str::is($selector, $identifier)) {
                continue;
            }

            $isExact = ! str_contains($selector, '*');
            $candidate = $compiler->probe($operation, $rule['value']);

            if (is_string($candidate)) {
                $message = "Pagination rule [{$selector}] in [{$this->definition}] cannot apply to [{$identifier}] at [{$operation->source->rawSource->node->location}]: {$candidate}";

                if ($isExact && (! $qualifiedExact || $rule['source'] !== null)) {
                    throw new InvalidDefinitionException($message);
                }

                $this->skipped[$message] = true;
                continue;
            }

            $this->matched[$index] = true;
            $rank = ($isExact ? 2 : 0) + ($rule['source'] !== null ? 1 : 0);
            $candidates[$rank][] = ['selector' => $selector, 'value' => $candidate];
        }

        $selected = null;
        $selectedBy = null;

        ksort($candidates);

        foreach (array_last($candidates) ?? [] as $candidate) {
            if ($selected !== null && $selected->configuration->key() !== $candidate['value']->configuration->key()) {
                throw new InvalidDefinitionException("Pagination rules [{$selectedBy}] and [{$candidate['selector']}] in [{$this->definition}] select different protocols for [{$identifier}]. Add an exact operation override.");
            }

            if ($selected === null || strcmp(serialize($candidate['value']->configuration), serialize($selected->configuration)) < 0) {
                $selected = $candidate['value'];
                $selectedBy = $candidate['selector'];
            }
        }

        if ($selected !== null) {
            $compiler->validate($operation, $selected);
        }

        return $selected;
    }

    /**
     * Report inapplicable pattern matches in a stable order.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        $warnings = array_keys($this->skipped);
        sort($warnings, SORT_STRING);

        return $warnings;
    }

    /**
     * Reject policies that have no source-compatible operation.
     */
    public function validate(): void
    {
        foreach ($this->rules as $index => $rule) {
            if (isset($this->matched[$index])) {
                continue;
            }

            throw InvalidDefinitionException::withSuggestions(
                "Pagination rule [{$rule['operation']}] in [{$this->definition}] matches no eligible operation.",
                $rule['operation'],
                array_map(strval(...), array_keys($this->available)),
            );
        }
    }
}
