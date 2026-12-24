<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation\Concerns;

use Generator;

use function array_keys;
use function array_map;

trait SelectsQualifiedRules
{
    /** @var array<string, array<int, true>> */
    private array $matched = [];

    /** @var array<string, array<array-key, true>> */
    private array $available = [];

    /**
     * Prefer an exact source scope while counting every matching registration.
     *
     * @template T of array{source: ?string, operation: string}|array{source: ?string, scheme: string}
     * @param list<T> $rules
     * @return null|T
     */
    private function selectRule(string $kind, array $rules, string $name, string $source): ?array
    {
        $selected = null;

        foreach ($this->matchingRules($kind, $rules, $name, $source) as $rule) {
            if ($selected === null || $rule['source'] !== null) {
                $selected = $rule;
            }
        }

        return $selected;
    }

    /**
     * Record every eligible exact rule independently of winner selection.
     *
     * @template T of array{source: ?string, operation: string}|array{source: ?string, scheme: string}
     * @param list<T> $rules
     * @return Generator<int, T>
     */
    private function matchingRules(string $kind, array $rules, string $name, string $source): Generator
    {
        $this->available[$kind][$name] = true;

        foreach ($rules as $index => $rule) {
            if (($rule['operation'] ?? $rule['scheme']) !== $name || ($rule['source'] !== null && $rule['source'] !== $source)) {
                continue;
            }

            $this->matched[$kind][$index] = true;

            // @phpstan-ignore generator.valueType (the rule is yielded unchanged, but comparing its fields makes PHPStan forget the template)
            yield $index => $rule;
        }
    }

    /**
     * Return the names available for a stale-rule diagnostic.
     *
     * @return list<string>
     */
    private function availableNames(string $kind): array
    {
        return array_map(strval(...), array_keys($this->available[$kind] ?? []));
    }
}
