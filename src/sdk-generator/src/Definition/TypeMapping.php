<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\SourceFiles;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\Yaml\BigInteger;
use InvalidArgumentException;
use stdClass;

use function array_any;
use function array_key_exists;
use function array_keys;
use function implode;
use function is_string;
use function preg_match;
use function serialize;
use function str_starts_with;
use function trim;
use function usort;

/**
 * @phpstan-import-type SourceValue from SourceNode
 */
class TypeMapping
{
    /** @var list<array{kind: 'extension'|'format'|'pointer'|'schema', selector: string, type: ExternalType|string, source: ?string, file: ?string, value: mixed}> */
    private array $rules = [];

    /** @var list<EnumRule> */
    private array $enums = [];

    private ?EnumMode $defaultEnumMode = null;

    /** @var list<array{schema: string, property: string, mapping: array<string, string>, source: ?string}> */
    private array $discriminators = [];

    private string $dateFormat = 'Y-m-d';

    private string $dateTimeFormat = 'Y-m-d\TH:i:s.uP';

    /**
     * Map an exact entry-document component name, optionally within one source.
     */
    public function schema(string $name, string|ExternalType $type, ?string $source = null): static
    {
        $this->rules[] = ['kind' => 'schema', 'selector' => $name, 'type' => $type, 'source' => $source, 'file' => null, 'value' => null];

        return $this;
    }

    /**
     * Map a current schema pointer in the entry document or an explicit local file.
     */
    public function pointer(string $pointer, string|ExternalType $type, ?string $source = null, ?string $file = null): static
    {
        $this->rules[] = ['kind' => 'pointer', 'selector' => $pointer, 'type' => $type, 'source' => $source, 'file' => $file, 'value' => null];

        return $this;
    }

    /**
     * Map an exact schema format without replacing unsupported structure.
     */
    public function format(string $format, string|ExternalType $type): static
    {
        $this->rules[] = ['kind' => 'format', 'selector' => $format, 'type' => $type, 'source' => null, 'file' => null, 'value' => null];

        return $this;
    }

    /**
     * Map schemas carrying the given extension name and exact value.
     *
     * @param SourceValue $value
     */
    public function extension(string $name, array|stdClass|BigInteger|string|int|float|bool|null $value, string|ExternalType $type): static
    {
        $this->rules[] = ['kind' => 'extension', 'selector' => $name, 'type' => $type, 'source' => null, 'file' => null, 'value' => $value];

        return $this;
    }

    /**
     * Set the fallback representation for declared enums without an explicit policy.
     */
    public function defaultEnumMode(EnumMode $mode): static
    {
        $this->defaultEnumMode = $mode;

        return $this;
    }

    /**
     * Choose the representation of a named enum schema.
     */
    public function enum(string $schema, EnumMode $mode, ?string $source = null): static
    {
        $this->enums[] = new EnumRule('schema', $schema, $mode, $source);

        return $this;
    }

    /**
     * Choose an inline or referenced enum's representation at its current source pointer.
     */
    public function enumAt(string $pointer, EnumMode $mode, ?string $source = null, ?string $file = null): static
    {
        $this->enums[] = new EnumRule('pointer', $pointer, $mode, $source, $file);

        return $this;
    }

    /**
     * Override a named union's discriminator and optional value-to-schema mapping.
     *
     * @param array<string, string> $mapping
     */
    public function discriminator(string $schema, string $property, array $mapping = [], ?string $source = null): static
    {
        $this->discriminators[] = ['schema' => $schema, 'property' => $property, 'mapping' => $mapping, 'source' => $source];

        return $this;
    }

    /**
     * Set the PHP format used to serialize date values on the wire.
     */
    public function dateFormat(string $format): static
    {
        $this->dateFormat = $format;

        return $this;
    }

    /**
     * Set the PHP format used to serialize date-time values on the wire.
     */
    public function dateTimeFormat(string $format): static
    {
        $this->dateTimeFormat = $format;

        return $this;
    }

    /**
     * Validate definition-owned contracts before reading any provider document.
     *
     * @param array<array-key, SourceConfiguration> $sources
     */
    public function freeze(PackageLayout $package, array $sources): TypeConfiguration
    {
        $definition = $package->definition;
        $files = new SourceFiles($package->root);
        $rules = [];
        $registered = [];

        foreach ($this->rules as $settings) {
            $selector = $settings['selector'];
            $kind = $settings['kind'];
            $this->validateSource($settings['source'], $sources, $definition);

            if ($kind === 'pointer') {
                if ($selector !== '' && (! str_starts_with($selector, '/') || preg_match('/~(?:[^01]|$)/', $selector))) {
                    throw new InvalidDefinitionException("Invalid type pointer [{$selector}] in [{$definition}].");
                }
            } elseif (trim($selector) === '') {
                throw new InvalidDefinitionException("A {$kind} type selector in [{$definition}] must not be empty.");
            }

            if ($kind === 'extension' && ! str_starts_with($selector, 'x-')) {
                throw new InvalidDefinitionException("Type extension [{$selector}] in [{$definition}] must start with [x-].");
            }

            try {
                $file = $settings['file'] === null ? null : $files->file($settings['file']);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidDefinitionException("Type pointer [{$selector}] in [{$definition}]: {$exception->getMessage()}", previous: $exception);
            }

            $type = $settings['type'] instanceof ExternalType
                ? $settings['type']->freeze($package)
                : NativeType::normalize($settings['type'], $definition);
            $value = $kind === 'extension' ? SourceNode::from($settings['value'], new SourcePointer($definition, '', $definition)) : null;
            $rule = new TypeRule($kind, $selector, $type, $settings['source'], $file, $value);
            $key = serialize([$kind, $selector, $settings['source'], $file]);

            // Rules with the same key share a kind, so only extension rules keep values to compare.
            if (isset($registered[$key])
                && ($value === null || array_any($registered[$key], static fn (SourceNode $previous): bool => $value->equals($previous)))) {
                throw new InvalidDefinitionException("Duplicate type rule {$rule->describe()} in [{$definition}].");
            }

            $registered[$key] ??= [];

            if ($value !== null) {
                $registered[$key][] = $value;
            }

            $rules[] = $rule;
        }

        $enums = [];
        $registered = [];

        foreach ($this->enums as $rule) {
            $this->validateSource($rule->source, $sources, $definition);

            if ($rule->kind === 'pointer') {
                if ($rule->selector !== '' && (! str_starts_with($rule->selector, '/') || preg_match('/~(?:[^01]|$)/', $rule->selector))) {
                    throw new InvalidDefinitionException("Invalid enum pointer [{$rule->selector}] in [{$definition}].");
                }
            } elseif (trim($rule->selector) === '') {
                throw new InvalidDefinitionException("An enum schema name in [{$definition}] must not be empty.");
            }

            try {
                $file = $rule->file === null ? null : $files->file($rule->file);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidDefinitionException("Enum pointer [{$rule->selector}] in [{$definition}]: {$exception->getMessage()}", previous: $exception);
            }

            $key = serialize([$rule->kind, $rule->selector, $rule->source, $file]);

            if (isset($registered[$key])) {
                throw new InvalidDefinitionException("Duplicate enum rule for [{$rule->selector}] in [{$definition}].");
            }

            $registered[$key] = true;
            $enums[] = new EnumRule($rule->kind, $rule->selector, $rule->mode, $rule->source, $file);
        }

        $discriminators = [];
        $registered = [];

        foreach ($this->discriminators as $setting) {
            $schema = $setting['schema'];
            $this->validateSource($setting['source'], $sources, $definition);

            if (trim($schema) === '') {
                throw new InvalidDefinitionException("A discriminator schema name in [{$definition}] must not be empty.");
            }

            $key = serialize([$schema, $setting['source']]);

            if (isset($registered[$key])) {
                throw new InvalidDefinitionException("Duplicate discriminator rule for [{$schema}] in [{$definition}].");
            }

            $registered[$key] = true;
            $mapping = [];

            foreach ($setting['mapping'] as $value => $target) {
                if (! is_string($target) || trim($target) === '') {
                    throw new InvalidDefinitionException("Discriminator [{$setting['schema']}] target for [{$value}] in [{$definition}] must be a schema name or reference.");
                }

                $mapping[$value] = $target;
            }

            $discriminators[] = [...$setting, 'mapping' => $mapping];
        }

        if ($this->dateFormat === '' || $this->dateTimeFormat === '') {
            throw new InvalidDefinitionException("Wire date formats in [{$definition}] must not be empty.");
        }

        usort($rules, static fn (TypeRule $left, TypeRule $right): int => $right->priority() <=> $left->priority());
        usort($enums, static fn (EnumRule $left, EnumRule $right): int => $right->priority() <=> $left->priority());

        return new TypeConfiguration($definition, $rules, $enums, $discriminators, $this->dateFormat, $this->dateTimeFormat, $this->defaultEnumMode);
    }

    /**
     * Reject misspelled source qualifications before provider loading.
     *
     * @param array<array-key, SourceConfiguration> $sources
     */
    private function validateSource(?string $source, array $sources, string $definition): void
    {
        if ($source !== null && ! array_key_exists($source, $sources)) {
            throw new InvalidDefinitionException("Type policy source [{$source}] in [{$definition}] is not configured. Available sources: " . implode(', ', array_keys($sources)) . '.');
        }
    }
}
