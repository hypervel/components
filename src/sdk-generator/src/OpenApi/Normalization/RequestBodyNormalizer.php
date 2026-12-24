<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Normalization;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\Parameter;
use Hypervel\SdkGenerator\OpenApi\Model\RequestBody;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceKind;

use function array_any;
use function in_array;

class RequestBodyNormalizer
{
    /**
     * Share media normalization across body representations.
     */
    public function __construct(private readonly MediaNormalizer $media)
    {
    }

    /**
     * Normalize a declared body while leaving its schemas for mapping-aware traversal.
     *
     * @param list<Parameter> $parameters
     */
    public function forOperation(OperationMetadata $operation, ReferenceResolver $references, array $parameters): ?RequestBody
    {
        if ($references->version($operation->rawSource) === OpenApiVersion::Swagger20) {
            return $this->swagger($operation, $references, $parameters);
        }

        $rawSource = $operation->rawSource->get('requestBody');

        if ($rawSource === null) {
            return null;
        }

        if ($operation->method === 'TRACE') {
            throw new InvalidOpenApiException('HTTP does not permit a TRACE request body.', $rawSource->node->location);
        }

        $source = $rawSource;
        $seen = [];
        $description = null;

        while (true) {
            if ($source->node->kind !== SourceKind::Object) {
                throw new InvalidOpenApiException('A request body must be an object.', $source->node->location);
            }

            if (isset($seen[$source->address->key()])) {
                throw new InvalidOpenApiException('Cyclic request body reference.', $source->node->location);
            }

            $seen[$source->address->key()] = true;
            $reference = $source->get('$ref');

            if ($reference === null) {
                break;
            }

            if (in_array($references->version($source), [OpenApiVersion::OpenApi31, OpenApiVersion::OpenApi32], true)) {
                $description ??= $source->get('description');
            }

            $source = $references->resolve($reference, ReferenceKind::RequestBody);
        }

        $content = $source->get('content');

        if ($content === null) {
            throw new InvalidOpenApiException('A request body must declare content.', $source->node->location->child('content'));
        }

        $representations = $this->media->content($content);

        if ($representations === []) {
            throw new InvalidOpenApiException('The request body has no media representations to generate.', $content->node->location);
        }

        $required = $source->get('required');

        if ($required !== null && $required->node->kind !== SourceKind::Boolean) {
            throw new InvalidOpenApiException('Request body required must be a boolean.', $required->node->location);
        }

        $declaredDescription = $source->get('description');

        foreach ([$description, $declaredDescription] as $value) {
            if ($value !== null && $value->node->kind !== SourceKind::String) {
                throw new InvalidOpenApiException('A request body description must be a string.', $value->node->location);
            }
        }

        return new RequestBody(
            'body',
            $required?->node->boolean() ?? false,
            $description?->node->string() ?? $declaredDescription?->node->string(),
            $representations,
            $rawSource,
            $source,
        );
    }

    /**
     * Adapt a Swagger payload or group its named form parameters into one body.
     *
     * @param list<Parameter> $parameters
     */
    private function swagger(OperationMetadata $operation, ReferenceResolver $references, array $parameters): ?RequestBody
    {
        $fields = [];

        foreach ($parameters as $parameter) {
            if ($parameter->location === 'body') {
                return new RequestBody(
                    $parameter->name,
                    $parameter->required,
                    $parameter->description,
                    $this->media->swagger($operation, $references, 'consumes', $parameter->rawSource, $parameter->schema),
                    $parameter->rawSource,
                    $parameter->declaration,
                );
            }

            if ($parameter->location === 'formData') {
                $fields[] = $parameter;
            }
        }

        if ($fields === []) {
            return null;
        }

        $content = $this->media->swagger($operation, $references, 'consumes', $fields[0]->rawSource, null);

        foreach ($content as $candidate) {
            $name = $candidate->type->type . '/' . $candidate->type->subtype;

            if (! in_array($name, ['application/x-www-form-urlencoded', 'multipart/form-data'], true)) {
                throw new InvalidOpenApiException("Form parameter [{$fields[0]->name}] requires declared form-compatible consumes.", $candidate->rawSource->node->location);
            }
        }

        return new RequestBody(
            'body',
            array_any($fields, static fn (Parameter $field): bool => $field->required),
            null,
            $content,
            $operation->rawSource,
            $operation->rawSource,
            $fields,
        );
    }
}
