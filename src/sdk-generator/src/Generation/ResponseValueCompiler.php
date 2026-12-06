<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\ResponseConfiguration;
use Hypervel\SdkGenerator\Definition\ResponseMode;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseDecoder;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseValue;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaPath;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function in_array;
use function str_ends_with;

class ResponseValueCompiler
{
    /**
     * Share schema and mapping resolution for selected response values.
     */
    public function __construct(
        private readonly RawBodyResolver $rawBodies,
        private readonly SchemaResolver $schemas,
        private readonly SchemaCompositionResolver $compositions,
        private readonly SchemaPathCompiler $paths,
        private readonly TypeResolver $types,
    ) {
    }

    /**
     * Compile a body-bearing response without confusing raw bytes with encoded values.
     */
    public function compile(
        ?SourceTarget $schema,
        MediaType $media,
        SourcePointer $location,
        ?ResponseConfiguration $mapping = null,
    ): ResponseValue {
        $mode = $mapping->mode ?? ResponseMode::Automatic;

        if ($mode === ResponseMode::NoContent) {
            return new ResponseValue(ResponseDecoder::None);
        }

        if ($mode === ResponseMode::Stream) {
            return new ResponseValue(ResponseDecoder::Stream);
        }

        $segments = $mapping->path ?? [];
        $type = $mapping?->type;

        if ($schema !== null && $this->rawBodies->resolve($schema) !== null) {
            $decoder = ResponseDecoder::Stream;
        } elseif ($media->isRange()) {
            if ($schema !== null || $type !== null || $segments !== [] || $mode === ResponseMode::JsonLines) {
                throw new InvalidDefinitionException("Typed response decoding at [{$location}] requires a concrete ResponseMapping::media() choice or an explicit stream mapping.");
            }

            $decoder = ResponseDecoder::Stream;
        } else {
            $decoder = match (true) {
                $mode === ResponseMode::JsonLines => ResponseDecoder::JsonLines,
                $media->subtype === 'json', str_ends_with($media->subtype, '+json') => ResponseDecoder::Json,
                $media->subtype === 'xml', str_ends_with($media->subtype, '+xml') => ResponseDecoder::Xml,
                $media->type === 'text' => ResponseDecoder::Text,
                default => ResponseDecoder::Stream,
            };
        }

        if (in_array($decoder, [ResponseDecoder::Xml, ResponseDecoder::Stream], true)) {
            if ($type !== null || $segments !== [] || $mode === ResponseMode::JsonLines) {
                throw new InvalidDefinitionException("Response decoder [{$decoder->name}] at [{$location}] cannot apply decoded path/type or JSON-lines settings.");
            }

            return new ResponseValue($decoder);
        }

        if ($decoder === ResponseDecoder::Text && $segments !== []) {
            throw new InvalidDefinitionException("Text response at [{$location}] cannot have an envelope path; paths require JSON or JSON-lines decoding.");
        }

        if ($schema === null) {
            if ($segments !== []) {
                throw new InvalidDefinitionException("Response path at [{$location}] requires a declared container schema.");
            }

            $kinds = $type === null ? null : $this->types->mappedTypes($type, null, $location);

            if ($decoder === ResponseDecoder::Text) {
                $this->validateText($kinds, $location);
            }

            return new ResponseValue($decoder, new SchemaPath([], [], null, $type));
        }

        if ($decoder === ResponseDecoder::Text) {
            $kinds = $type === null
                ? $this->compositions->rootTypes($schema)
                : $this->types->mappedTypes($type, $this->schemas->outerTypes($schema), $location);
            $this->validateText($kinds, $location);

            return new ResponseValue($decoder, new SchemaPath([], [], new SchemaUse($schema, SchemaDirection::Output, type: $type, kinds: ['string'])));
        }

        $path = $this->paths->compile(new SchemaUse($schema, SchemaDirection::Output, type: $type), $segments);

        if ($path->schema === null && $path->opaqueType !== null) {
            $this->types->mappedTypes($path->opaqueType, null, $location);
        }

        return new ResponseValue($decoder, $path);
    }

    /**
     * Report codec incompatibility before queueing a schema use restricted to strings.
     *
     * @param null|list<string> $kinds
     */
    private function validateText(?array $kinds, SourcePointer $location): void
    {
        if ($kinds !== null && $kinds !== [] && ! in_array('string', $kinds, true)) {
            throw new InvalidDefinitionException("Text response at [{$location}] supplies a string, but its effective schema excludes strings; use a compatible type mapping or correct the source with a patch.");
        }
    }
}
