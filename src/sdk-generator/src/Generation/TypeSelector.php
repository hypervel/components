<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Generator;
use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Definition\TypeConfiguration;
use Hypervel\SdkGenerator\Definition\TypeRule;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaRegistry;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function array_keys;
use function array_map;
use function in_array;
use function is_array;
use function is_string;
use function str_starts_with;

class TypeSelector
{
    /** @var array<string, array<int, true>> */
    private array $matched = [];

    /** @var array<string, array<array-key, true>> */
    private array $available = [];

    /**
     * Track policy use for one generation without retaining provider graphs.
     */
    public function __construct(private readonly TypeConfiguration $configuration)
    {
    }

    /**
     * Select a mapping while counting every eligible rule, including overridden rules.
     */
    public function select(SourceTarget $schema, ReferenceResolver $source): ?TypeRule
    {
        [$name, $entry, $opaque] = $this->context($schema, $source);
        $this->available['pointer'][$schema->address->pointer] = true;

        if ($name !== null) {
            $this->available['schema'][$name] = true;
        }

        if (! $opaque) {
            if (is_string($format = $schema->node->get('format')?->value)) {
                $this->available['format'][$format] = true;
            }

            if (is_array($schema->node->value)) {
                foreach ($schema->node->value as $key => $value) {
                    if (str_starts_with((string) $key, 'x-')) {
                        $this->available['extension'][(string) $key] = true;
                    }
                }
            }
        }

        $selected = null;

        foreach ($this->matchingRules($schema, $name, $entry, $opaque) as $index => $rule) {
            $this->matched['type'][$index] = true;

            if ($selected === null) {
                $selected = $rule;
            } elseif ($selected->kind === 'extension' && $rule->kind === 'extension') {
                throw new InvalidDefinitionException("Competing type rules {$selected->describe()} and {$rule->describe()} in [{$this->configuration->definition}] match [{$schema->node->location}]. Add an exact schema or pointer mapping to resolve the conflict.");
            }
        }

        return $selected;
    }

    /**
     * Inspect a possible mapping without recording eligibility or resolving conflicts.
     */
    public function hasMapping(SourceTarget $schema, ReferenceResolver $source): bool
    {
        return $this->matchingRules($schema, ...$this->context($schema, $source))->valid();
    }

    /**
     * Preserve policy-bearing aliases without marking inspected rules as eligible.
     */
    public function hasPolicy(SourceTarget $schema, ReferenceResolver $source): bool
    {
        [$name, $entry, $opaque] = $this->context($schema, $source);

        if ($this->matchingRules($schema, $name, $entry, $opaque)->valid()) {
            return true;
        }

        foreach ($this->configuration->enums as $rule) {
            if ($rule->matches($schema, $name, $entry)) {
                return true;
            }
        }

        if ($name !== null) {
            foreach ($this->configuration->discriminators as $rule) {
                if ($rule['schema'] === $name && ($rule['source'] === null || $rule['source'] === $schema->node->location->source)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Keep explicit true neutral only when no child mapping changes its conversion.
     */
    public function isUnconstrained(bool|SourceTarget $constraint, ReferenceResolver $source): bool
    {
        return Schema::booleanValue($constraint) === true
            && (! $constraint instanceof SourceTarget || ! $this->hasMapping($constraint, $source));
    }

    /**
     * Derive entry naming and dialect context without recording policy eligibility.
     *
     * @return array{?string, string, bool}
     */
    private function context(SourceTarget $schema, ReferenceResolver $source): array
    {
        $entry = $source->entry();
        $opaque = ! $source->scope($schema)->isSupported()
            || (! $source->version($schema)->hasSchemaIdentifiers() && $schema->get('$ref') !== null);

        return [$source->registry()->name($schema), $entry->address->file, $opaque];
    }

    /**
     * Match the same qualified rules for inspection and actual selection.
     *
     * @return Generator<int, TypeRule>
     */
    private function matchingRules(SourceTarget $schema, ?string $name, string $entry, bool $opaque): Generator
    {
        foreach ($this->configuration->rules as $index => $rule) {
            if ((! $opaque || in_array($rule->kind, ['pointer', 'schema'], true)) && $rule->matches($schema, $name, $entry)) {
                yield $index => $rule;
            }
        }
    }

    /**
     * Reject a configured type pointer when a consumed position has another role.
     */
    public function rejectNonSchema(SourceTarget $target, string $entry): void
    {
        foreach ($this->configuration->rules as $rule) {
            if ($rule->kind === 'pointer' && $rule->matches($target, null, $entry)) {
                throw new InvalidDefinitionException("Type rule {$rule->describe()} in [{$this->configuration->definition}] targets a non-schema position at [{$target->node->location}].");
            }
        }

        foreach ($this->configuration->enums as $rule) {
            if ($rule->kind === 'pointer' && $rule->matches($target, null, $entry)) {
                throw new InvalidDefinitionException("The {$rule->describe()} rule in [{$this->configuration->definition}] targets a non-schema position at [{$target->node->location}].");
            }
        }
    }

    /**
     * Return the declared-enum fallback without treating it as a matching source policy.
     */
    public function defaultEnumMode(): EnumMode
    {
        return $this->configuration->defaultEnumMode ?? EnumMode::Native;
    }

    /**
     * Select a reachable enum's pointer or component policy without revisiting provider files.
     */
    public function enumMode(SourceTarget $schema, SchemaRegistry $registry): ?EnumMode
    {
        $name = $registry->name($schema);
        $this->available['enum pointer'][$schema->address->pointer] = true;

        if ($name !== null) {
            $this->available['enum'][$name] = true;
        }

        $mode = null;

        foreach ($this->configuration->enums as $index => $rule) {
            if ($rule->matches($schema, $name, $registry->entry->address->file)) {
                $this->matched['enum'][$index] = true;
                $mode ??= $rule->mode;
            }
        }

        return $mode;
    }

    /**
     * Select a reachable named schema's discriminator override.
     *
     * @return null|array{schema: string, property: string, mapping: array<string, string>, source: ?string}
     */
    public function discriminator(string $schema, string $source): ?array
    {
        return $this->namedRule('discriminator', $this->configuration->discriminators, $schema, $source);
    }

    /**
     * Reject unused rules after traversal without loading excluded source graphs.
     */
    public function validate(): void
    {
        foreach ($this->configuration->rules as $index => $rule) {
            if (! isset($this->matched['type'][$index])) {
                $this->unknown($rule->kind, $rule->selector, $rule->describe());
            }
        }

        foreach ($this->configuration->enums as $index => $rule) {
            if (! isset($this->matched['enum'][$index])) {
                $this->unknown($rule->kind === 'pointer' ? 'enum pointer' : 'enum', $rule->selector, $rule->describe());
            }
        }

        foreach ($this->configuration->discriminators as $index => $rule) {
            if (! isset($this->matched['discriminator'][$index])) {
                $description = "discriminator [{$rule['schema']}]";

                if ($rule['source'] !== null) {
                    $description .= " for source [{$rule['source']}]";
                }

                $this->unknown('discriminator', $rule['schema'], $description);
            }
        }
    }

    /**
     * Apply a source-qualified named policy over its unqualified default.
     *
     * @template T of array{schema: string, source: ?string}
     * @param list<T> $rules
     * @return null|T
     */
    private function namedRule(string $kind, array $rules, string $schema, string $source): ?array
    {
        $this->available[$kind][$schema] = true;
        $selected = null;

        foreach ($rules as $index => $rule) {
            if ($rule['schema'] !== $schema || ($rule['source'] !== null && $rule['source'] !== $source)) {
                continue;
            }

            $this->matched[$kind][$index] = true;

            if ($selected === null || $rule['source'] !== null) {
                $selected = $rule;
            }
        }

        // @phpstan-ignore return.type (the rule is returned unchanged, but comparing its fields makes PHPStan forget the template)
        return $selected;
    }

    /**
     * Report an unused rule with nearby names from eligible model positions.
     */
    private function unknown(string $kind, string $selector, string $description): never
    {
        $available = array_map(strval(...), array_keys($this->available[$kind] ?? []));

        throw InvalidDefinitionException::withSuggestions(
            "The {$description} rule in [{$this->configuration->definition}] matches no eligible schema.",
            $selector,
            $available,
        );
    }
}
