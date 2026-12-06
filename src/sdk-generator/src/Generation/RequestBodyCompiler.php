<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\BodyEncoder;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledRequestBody;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\RequestBody;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Normalization\MediaNormalizer;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;

use function in_array;
use function str_ends_with;

class RequestBodyCompiler
{
    /**
     * Share source, media and schema policies for selected request bodies.
     */
    public function __construct(
        private readonly ReferenceResolver $references,
        private readonly MediaSelector $media,
        private readonly MediaNormalizer $mediaNormalizer,
        private readonly RawBodyResolver $rawBodies,
        private readonly SchemaCompositionResolver $compositions,
        private readonly FormCompiler $forms,
    ) {
    }

    /**
     * Compile one selected representation without consuming unused body schemas.
     *
     * @param list<MediaType> $preferences
     */
    public function compile(OperationMetadata $operation, ?RequestBody $body, array $preferences = []): ?CompiledRequestBody
    {
        if ($body === null) {
            if ($preferences !== []) {
                throw new InvalidDefinitionException("Request-media preferences for [{$operation->id()}] at [{$operation->rawSource->node->location}] require a declared request body.");
            }

            return null;
        }

        $type = $this->media->select($body->content, $preferences);

        if ($type === null) {
            throw new InvalidDefinitionException("Request body for [{$operation->id()}] at [{$body->rawSource->node->location}] requires a covering concrete requestMedia() or variant media choice.");
        }

        $selected = $this->media->resolve($body->content, $type);
        $content = $selected->content;
        $this->mediaNormalizer->validate($content, $this->references->version($body->declaration));
        $raw = $content->schema === null ? null : $this->rawBodies->resolve($content->schema);

        if ($raw?->get('type')?->node->value === 'file') {
            throw new InvalidOpenApiException('Swagger file values are allowed in formData or responses, not request body schemas.', $raw->node->location);
        }

        $encoder = match (true) {
            $raw !== null => BodyEncoder::Stream,
            $type->subtype === 'json', str_ends_with($type->subtype, '+json') => BodyEncoder::Json,
            $type->type === 'application' && $type->subtype === 'x-www-form-urlencoded' => BodyEncoder::Form,
            $type->type === 'multipart' && $type->subtype === 'form-data' => BodyEncoder::Multipart,
            $type->subtype === 'xml', str_ends_with($type->subtype, '+xml') => BodyEncoder::Xml,
            $type->type === 'text' => BodyEncoder::Text,
            default => BodyEncoder::Stream,
        };

        if (in_array($encoder, [BodyEncoder::Form, BodyEncoder::Multipart], true)) {
            return new CompiledRequestBody($body, $selected, $encoder, form: $this->forms->compile($body, $selected));
        }

        $schema = null;

        if ($content->schema !== null && in_array($encoder, [BodyEncoder::Json, BodyEncoder::Text], true)) {
            if ($encoder === BodyEncoder::Text) {
                $types = $this->compositions->rootTypes($content->schema);

                if ($types !== null && $types !== [] && ! in_array('string', $types, true)) {
                    throw new InvalidDefinitionException("Text request body at [{$content->schema->node->location}] requires a string-compatible type mapping or source patch.");
                }
            }

            $schema = new SchemaUse($content->schema, SchemaDirection::Input, kinds: $encoder === BodyEncoder::Text ? ['string'] : null);
        }

        return new CompiledRequestBody($body, $selected, $encoder, $schema);
    }
}
