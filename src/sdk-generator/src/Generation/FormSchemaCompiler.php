<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\FormSchema;
use Hypervel\SdkGenerator\OpenApi\Model\MediaContent;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Normalization\EncodingNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function array_diff;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_values;

class FormSchemaCompiler
{
    /**
     * Share source composition, membership and encoding normalization.
     */
    public function __construct(
        private readonly ReferenceResolver $references,
        private readonly SchemaResolver $schemas,
        private readonly ObjectNormalizer $objects,
        private readonly EncodingNormalizer $encodings,
    ) {
    }

    /**
     * Compile a modern form's fields without applying JSON policies to its container.
     */
    public function compile(MediaContent $content, MediaType $media): FormSchema
    {
        if ($content->schema === null) {
            throw new InvalidOpenApiException('A form body requires a declared object schema; correct the source with a patch.', $content->rawSource->node->location);
        }

        [$branches, $types, $groups] = $this->schemas->probe([$content->schema], isTerminal: function (SourceTarget $source): bool {
            if (! $this->references->scope($source)->isSupported()) {
                throw new InvalidOpenApiException('Form fields require known source structure; an opaque dialect needs a source patch, not a leaf type mapping.', $source->node->location);
            }

            return false;
        });
        $properties = [];
        $presence = [];
        $required = [];

        foreach ($branches as $key => $branch) {
            if ($branch->structuralKeywords !== [] || $groups[$key] === null) {
                throw new InvalidOpenApiException('Form fields require an object without structural keywords or alternatives; correct the source with a patch.', $branch->rawSource->node->location);
            }

            foreach ($groups[$key] as $group) {
                $presence[] = $group;
                $required += $group->required();
            }

            foreach ($branch->properties as $name => $property) {
                $properties[$name] ??= $property;
            }
        }

        if (array_values(array_diff($types ?? [], ['null'])) !== ['object']) {
            throw new InvalidOpenApiException('A form body requires a known object shape; a leaf type mapping cannot supply its fields.', $content->schema->node->location);
        }

        $shape = $this->objects->normalize(
            array_values($branches),
            fn (array $sources): bool => $this->schemas->isExcluded($sources, SchemaDirection::Input),
            additionalRequired: $required,
        );
        $encodings = $this->encodings->normalize($content, $media, array_map(strval(...), array_keys($properties)), $shape->excluded);
        $primary = $this->schemas->resolve($content->schema);

        foreach ($this->schemas->identities(
            $content->schema,
            fn (SourceTarget $target): bool => ! $this->schemas->resolve($target)->hasLocalConstraints(
                static fn (bool|SourceTarget $constraint): bool => Schema::booleanValue($constraint) === true,
            ),
            singleAllOf: true,
        ) as $target) {
            $primary = $this->schemas->resolve($target);

            if ($this->references->registry()->name($target) !== null) {
                break;
            }
        }

        return new FormSchema($shape, $encodings, $primary, array_intersect_key($properties, $shape->properties), $presence);
    }
}
