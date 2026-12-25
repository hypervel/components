<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Normalization;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Yaml\BigInteger;

use function floor;
use function in_array;
use function is_float;
use function is_int;
use function str_starts_with;

class SchemaNormalizer
{
    /**
     * Normalize one schema while leaving its child graph for reachable traversal.
     */
    public function normalize(SourceTarget $source, OpenApiVersion $version): Schema
    {
        return $this->parse($source, $version, inline: false);
    }

    /**
     * Normalize a Swagger Parameter, Header or Items value at its original pointer.
     */
    public function normalizeInline(SourceTarget $source): Schema
    {
        return $this->parse($source, OpenApiVersion::Swagger20, inline: true);
    }

    /**
     * Read only the outer wire shape owned by an explicit type mapping.
     */
    public function normalizeOuter(SourceTarget $source, OpenApiVersion $version, bool $inline = false): Schema
    {
        return $this->parse($source, $version, $inline, outer: true);
    }

    /**
     * Read the supported vocabulary without expanding or relocating source nodes.
     */
    private function parse(SourceTarget $source, OpenApiVersion $version, bool $inline, bool $outer = false): Schema
    {
        $modern = in_array($version, [OpenApiVersion::OpenApi31, OpenApiVersion::OpenApi32], true);

        if ($source->node->kind === SourceKind::Boolean && $modern) {
            return new Schema($source, never: ! $source->node->value);
        }

        if ($source->node->kind !== SourceKind::Object) {
            throw new InvalidOpenApiException('A schema must be an object, or a boolean in OpenAPI 3.1 and later.', $source->node->location);
        }

        $reference = $source->get('$ref');

        if ($reference !== null) {
            if ($inline) {
                throw new InvalidOpenApiException('A Swagger inline value cannot use a schema reference.', $reference->node->location);
            }

            if ($reference->node->kind !== SourceKind::String) {
                throw new InvalidOpenApiException('A schema reference must be a URI string.', $reference->node->location);
            }

            if (! $modern) {
                return new Schema($source, reference: $reference);
            }
        }

        $types = $this->types($source, $modern, $inline);
        $nullable = match ($version) {
            OpenApiVersion::Swagger20 => $this->boolean($source, 'x-nullable'),
            OpenApiVersion::OpenApi30 => $this->boolean($source, 'nullable'),
            default => false,
        };

        if ($nullable && $types !== null && ! in_array('null', $types, true)) {
            $types[] = 'null';
        }

        if ($outer) {
            return new Schema(
                $source,
                types: $types,
                reference: $reference,
                composition: $inline ? [] : $this->composition($source, $version, $modern),
                structuralKeywords: $inline ? [] : $this->structuralKeywords($source),
                readOnly: ! $inline && $this->boolean($source, 'readOnly'),
                writeOnly: ! $inline && $version !== OpenApiVersion::Swagger20 && $this->boolean($source, 'writeOnly'),
            );
        }

        $format = $this->string($source, 'format');
        $enum = $source->get('enum');
        $enumValues = null;

        if ($enum !== null && ($enum->node->kind !== SourceKind::Array || ($enumValues = $enum->node->items()) === [])) {
            throw new InvalidOpenApiException('A schema enum must be a non-empty array.', $enum->node->location);
        }

        $this->constraints($source, $modern);
        $items = $source->get('items');

        if ($items !== null) {
            $this->schemaValue($items, $modern);
        } elseif (! $modern && $types !== null && in_array('array', $types, true)) {
            throw new InvalidOpenApiException('An array schema must declare items in this OpenAPI version.', $source->node->location->child('items'));
        }

        if ($inline) {
            foreach (['properties', 'additionalProperties', 'allOf', 'anyOf', 'oneOf', 'not'] as $field) {
                if (($value = $source->get($field)) !== null) {
                    throw new InvalidOpenApiException("A Swagger inline value cannot use [{$field}].", $value->node->location);
                }
            }

            return new Schema(
                $source,
                types: $types,
                items: $items ?? true,
                enum: $enumValues,
                extensibleEnum: $source->node->get('x-extensible-enum'),
                format: $format,
                default: $source->node->get('default'),
            );
        }

        $properties = $this->schemaMap($source->get('properties'), $modern);
        $required = $this->requiredProperties($source->get('required'));
        $additional = $source->get('additionalProperties');

        if ($additional !== null) {
            $this->schemaValue($additional, boolean: true);
        }

        $composition = $this->composition($source, $version, $modern);

        $prefixItems = $source->get('prefixItems');

        if ($prefixItems !== null && ! $modern) {
            throw new InvalidOpenApiException('Prefix items require OpenAPI 3.1 or later.', $prefixItems->node->location);
        }

        return new Schema(
            $source,
            types: $types,
            reference: $reference,
            properties: $properties,
            required: $required,
            items: $items ?? true,
            prefixItems: $prefixItems === null ? [] : $this->schemaList($prefixItems, boolean: true),
            additionalProperties: ! $modern && $additional?->node->kind === SourceKind::Boolean ? $additional->node->boolean() : ($additional ?? true),
            composition: $composition,
            structuralKeywords: $this->structuralKeywords($source),
            enum: $enumValues,
            extensibleEnum: $source->node->get('x-extensible-enum'),
            format: $format,
            title: $this->string($source, 'title'),
            description: $this->string($source, 'description'),
            readOnly: $this->boolean($source, 'readOnly'),
            writeOnly: $version === OpenApiVersion::Swagger20 ? false : $this->boolean($source, 'writeOnly'),
            deprecated: $version === OpenApiVersion::Swagger20 ? false : $this->boolean($source, 'deprecated'),
            default: $source->node->get('default'),
            constant: $modern ? $source->node->get('const') : null,
            discriminator: $source->get('discriminator'),
        );
    }

    /**
     * Retain composition targets that can constrain the root wire kind.
     *
     * @return array<string, non-empty-list<SourceTarget>>
     */
    private function composition(SourceTarget $source, OpenApiVersion $version, bool $modern): array
    {
        $composition = [];

        foreach (['allOf', 'anyOf', 'oneOf'] as $field) {
            if (($value = $source->get($field)) !== null) {
                if ($version === OpenApiVersion::Swagger20 && $field !== 'allOf') {
                    throw new InvalidOpenApiException("Swagger Schema Objects do not support [{$field}].", $value->node->location);
                }

                $composition[$field] = $this->schemaList($value, $modern);
            }
        }

        return $composition;
    }

    /**
     * Retain structural vocabulary for exact-mapping and reduction checks.
     *
     * @return array<string, SourceTarget>
     */
    private function structuralKeywords(SourceTarget $source): array
    {
        $structural = [];

        foreach (['not', 'if', 'then', 'else', 'patternProperties', 'propertyNames', 'unevaluatedProperties', 'dependentSchemas', 'dependentRequired', 'contains', 'minContains', 'maxContains', 'unevaluatedItems', '$dynamicRef'] as $field) {
            if (($value = $source->get($field)) !== null) {
                $structural[$field] = $value;
            }
        }

        return $structural;
    }

    /**
     * Preserve an absent type instead of inferring one from properties or examples.
     *
     * @return null|non-empty-list<string>
     */
    private function types(SourceTarget $source, bool $modern, bool $inline): ?array
    {
        $value = $source->get('type');

        if ($value === null && ! $inline) {
            return null;
        }

        if ($value?->node->kind === SourceKind::String) {
            $types = [$value->node];
        } else {
            $types = $modern && $value?->node->kind === SourceKind::Array ? $value->node->items() : [];

            if ($types === []) {
                throw new InvalidOpenApiException('A value type must be a string, or a non-empty array of strings in OpenAPI 3.1 and later.', $value?->node->location ?? $source->node->location->child('type'));
            }
        }

        $allowed = ['string', 'integer', 'number', 'boolean', 'array'];

        if (! $inline) {
            $allowed[] = 'object';
        }

        if ($modern) {
            $allowed[] = 'null';
        }

        $result = [];

        foreach ($types as $type) {
            if ($type->kind !== SourceKind::String || ! in_array($type->value, $allowed, true)) {
                throw new InvalidOpenApiException('The value type is not supported at this schema position.', $type->location);
            }

            if (in_array($type->value, $result, true)) {
                throw new InvalidOpenApiException('A schema type list must not contain duplicates.', $type->location);
            }

            $result[] = $type->value;
        }

        return $result;
    }

    /**
     * Retain property targets for later reachable-schema normalization.
     *
     * @return array<array-key, SourceTarget>
     */
    private function schemaMap(?SourceTarget $source, bool $boolean): array
    {
        if ($source === null) {
            return [];
        }

        if ($source->node->kind !== SourceKind::Object) {
            throw new InvalidOpenApiException('Schema properties must be an object.', $source->node->location);
        }

        $properties = [];

        foreach ($source->node->members() as $name => $node) {
            $target = new SourceTarget($node, $source->address->child($name));
            $this->schemaValue($target, $boolean);
            $properties[$name] = $target;
        }

        return $properties;
    }

    /**
     * Retain ordered schema alternatives and tuple positions without expanding them.
     *
     * @return non-empty-list<SourceTarget>
     */
    private function schemaList(SourceTarget $source, bool $boolean): array
    {
        if ($source->node->kind !== SourceKind::Array || ($nodes = $source->node->items()) === []) {
            throw new InvalidOpenApiException('This schema field must be a non-empty array of schemas.', $source->node->location);
        }

        $schemas = [];

        foreach ($nodes as $index => $node) {
            $target = new SourceTarget($node, $source->address->child($index));
            $this->schemaValue($target, $boolean);
            $schemas[] = $target;
        }

        return $schemas;
    }

    /**
     * Validate a schema-bearing position without traversing its contents.
     */
    private function schemaValue(SourceTarget $source, bool $boolean): void
    {
        if ($source->node->kind !== SourceKind::Object && (! $boolean || $source->node->kind !== SourceKind::Boolean)) {
            throw new InvalidOpenApiException('This position must contain a schema.', $source->node->location);
        }
    }

    /**
     * Read a required-property list without applying it to inline parameter presence.
     *
     * @return list<string>
     */
    private function requiredProperties(?SourceTarget $source): array
    {
        if ($source === null) {
            return [];
        }

        if ($source->node->kind !== SourceKind::Array) {
            throw new InvalidOpenApiException('Required properties must be an array of strings.', $source->node->location);
        }

        $result = [];

        foreach ($source->node->items() as $node) {
            if ($node->kind !== SourceKind::String || in_array($node->value, $result, true)) {
                throw new InvalidOpenApiException('Required properties must contain unique strings.', $node->location);
            }

            $result[] = $node->string();
        }

        return $result;
    }

    /**
     * Validate constraint metadata without enforcing provider-side value validation.
     */
    private function constraints(SourceTarget $source, bool $modern): void
    {
        foreach (['minLength', 'maxLength', 'minItems', 'maxItems', 'minProperties', 'maxProperties'] as $field) {
            $value = $source->get($field);

            if ($value === null) {
                continue;
            }

            $number = $value->node->value;
            $integer = $number instanceof BigInteger || is_int($number) || (is_float($number) && floor($number) === $number);
            $negative = $number instanceof BigInteger ? str_starts_with($number->toString(), '-') : $number < 0;

            if (! $integer || $negative) {
                throw new InvalidOpenApiException("[{$field}] must be a non-negative integer.", $value->node->location);
            }
        }

        foreach (['minimum', 'maximum', 'multipleOf', ...($modern ? ['exclusiveMinimum', 'exclusiveMaximum'] : [])] as $field) {
            $value = $source->get($field);

            if ($value === null) {
                continue;
            }

            $number = $value->node->value;
            $nonpositive = $number instanceof BigInteger
                ? str_starts_with($number->toString(), '-') || $number->toString() === '0'
                : $number <= 0;

            if (! in_array($value->node->kind, [SourceKind::Integer, SourceKind::Number], true) || ($field === 'multipleOf' && $nonpositive)) {
                throw new InvalidOpenApiException("[{$field}] must be numeric and multipleOf must be positive.", $value->node->location);
            }
        }

        if (! $modern) {
            $this->boolean($source, 'exclusiveMinimum');
            $this->boolean($source, 'exclusiveMaximum');
        }

        $this->boolean($source, 'uniqueItems');
        $this->string($source, 'pattern');
    }

    /**
     * Read optional schema text with its source-located failure.
     */
    private function string(SourceTarget $source, string $field): ?string
    {
        $value = $source->node->get($field);

        if ($value !== null && $value->kind !== SourceKind::String) {
            throw new InvalidOpenApiException("Schema field [{$field}] must be a string.", $value->location);
        }

        return $value?->string();
    }

    /**
     * Read an optional schema flag without coercing its source value.
     */
    private function boolean(SourceTarget $source, string $field): bool
    {
        $value = $source->node->get($field);

        if ($value !== null && $value->kind !== SourceKind::Boolean) {
            throw new InvalidOpenApiException("Schema field [{$field}] must be a boolean.", $value->location);
        }

        return $value?->boolean() ?? false;
    }
}
