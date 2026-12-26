<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledParameter;
use Hypervel\SdkGenerator\OpenApi\Model\Parameter;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaNode;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Model\ValueCodec;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\Yaml\BigInteger;

use function array_any;
use function array_diff;
use function in_array;
use function is_array;
use function is_finite;
use function is_float;
use function str_ends_with;
use function strtolower;

class ParameterCompiler
{
    /**
     * Share effective kind resolution with the input schema graph.
     */
    public function __construct(
        private readonly ReferenceResolver $references,
        private readonly SchemaCompositionResolver $compositions,
    ) {
    }

    /**
     * Choose content or style serialization without interpreting caller-encoded values.
     */
    public function compile(Parameter $parameter): CompiledParameter
    {
        $media = $parameter->contentType;
        $codec = match (true) {
            $media === null => ValueCodec::Style,
            $media->isRange() => ValueCodec::Raw,
            $media->subtype === 'json', str_ends_with($media->subtype, '+json') => ValueCodec::Json,
            $media->type === 'text' && $media->subtype === 'plain' => ValueCodec::Text,
            default => ValueCodec::Raw,
        };

        if ($codec === ValueCodec::Raw || $parameter->schema === null) {
            return new CompiledParameter($parameter, $codec, null);
        }

        $inline = $this->references->version($parameter->declaration) === OpenApiVersion::Swagger20;
        $kinds = null;

        if ($codec === ValueCodec::Style && $parameter->style === 'deepObject' && ! $parameter->explode) {
            throw new InvalidOpenApiException('The deepObject style requires explode: true.', $parameter->declaration->node->location);
        }

        if ($codec === ValueCodec::Style && in_array($parameter->style, ['spaceDelimited', 'pipeDelimited'], true) && $parameter->explode) {
            throw new InvalidOpenApiException("The {$parameter->style} style requires explode: false.", $parameter->declaration->node->location);
        }

        $explodedCookie = $codec === ValueCodec::Style && $parameter->location === 'cookie' && $parameter->explode;
        $allowed = match (true) {
            $codec === ValueCodec::Text, $explodedCookie => ['null', 'boolean', 'integer', 'number', 'string'],
            $codec === ValueCodec::Style && $parameter->style === 'deepObject' => ['object'],
            $codec === ValueCodec::Style && in_array($parameter->style, ['spaceDelimited', 'pipeDelimited'], true) => ['array', 'object'],
            default => null,
        };

        if ($allowed !== null) {
            $types = $this->compositions->rootTypes($parameter->schema);

            if ($types !== null && array_diff($types, $allowed) !== []) {
                if ($explodedCookie) {
                    throw new InvalidDefinitionException("Parameter [{$parameter->name}] at [{$parameter->rawSource->node->location}] has types incompatible with an exploded cookie; use explode: false or content for a structured cookie value.");
                }

                // @phpstan-ignore property.nonObject (a parameter without a style has a media type)
                $encoding = $parameter->style ?? $media->value;

                throw new InvalidDefinitionException("Parameter [{$parameter->name}] at [{$parameter->rawSource->node->location}] has types incompatible with [{$encoding}]; select a compatible type mapping or source patch.");
            }

            $kinds = $allowed;
        }

        return new CompiledParameter($parameter, $codec, new SchemaUse($parameter->schema, SchemaDirection::Input, $inline, kinds: $kinds));
    }

    /**
     * Validate a configured wire literal without applying nested schema constraints.
     */
    public function validateFixed(CompiledParameter $parameter, SourceNode $value): void
    {
        $this->validateLiteral($value);
        $kind = strtolower($value->kind->name);
        $types = $parameter->schema === null ? null : $this->compositions->resolve($parameter->schema)->types;
        $compatible = match ($parameter->codec) {
            ValueCodec::Raw => $value->kind === SourceKind::String,
            ValueCodec::Text => ! in_array($value->kind, [SourceKind::Object, SourceKind::Array], true),
            default => true,
        };

        $compatible = $compatible && LiteralValue::accepts($types, $value);

        if (! $compatible) {
            $source = $parameter->source;

            throw new InvalidDefinitionException("Fixed value at [{$value->location}] has an incompatible [{$kind}] wire value for parameter [{$source->name}] at [{$source->rawSource->node->location}].");
        }
    }

    /**
     * Reject numbers that cannot be emitted as fixed wire values.
     */
    private function validateLiteral(SourceNode $node): void
    {
        if ($node->value instanceof BigInteger || (is_float($node->value) && ! is_finite($node->value))) {
            throw new InvalidDefinitionException("Fixed value at [{$node->location}] must contain only representable integers and finite numbers.");
        }

        if (is_array($node->value)) {
            foreach ($node->value as $child) {
                $this->validateLiteral($child);
            }
        }
    }

    /**
     * Check retained literal constraints after enum policy resolution without invoking adapters.
     */
    public function validateFixedMembership(CompiledParameter $parameter, SourceNode $value, SchemaNode $node): void
    {
        if ($node->enum === null && ! LiteralValue::accepts($node->types, $value)) {
            throw new InvalidDefinitionException("Fixed value at [{$value->location}] has an incompatible wire kind for parameter [{$parameter->source->name}] at [{$parameter->source->rawSource->node->location}].");
        }

        if ($node->external !== null) {
            return;
        }

        $context = "Fixed value at [{$value->location}] for parameter [{$parameter->source->name}] at [{$parameter->source->rawSource->node->location}]";

        foreach ($node->composition->branches as $branch) {
            if ($branch->constant !== null && ! LiteralValue::equals($branch->constant, $value)) {
                throw new InvalidDefinitionException("{$context} differs from const at [{$branch->constant->location}].");
            }
        }

        $enum = $node->enum;

        if ($enum !== null && (! LiteralValue::accepts($enum->types, $value)
            || ($enum->mode === EnumMode::Native && $value->kind !== SourceKind::Null
                && ! array_any($enum->values, static fn (SourceNode $member): bool => LiteralValue::equals($member, $value))))) {
            throw new InvalidDefinitionException("{$context} is not accepted by its enum contract.");
        }
    }
}
