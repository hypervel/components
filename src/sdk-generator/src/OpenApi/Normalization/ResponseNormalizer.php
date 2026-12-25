<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Normalization;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\Response;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function in_array;
use function ksort;
use function preg_match;
use function str_starts_with;

class ResponseNormalizer
{
    /**
     * Share header and media normalization without storing operation state.
     */
    public function __construct(
        private readonly HeaderNormalizer $headers,
        private readonly MediaNormalizer $media,
    ) {
    }

    /**
     * Read status declarations without following unselected response references.
     *
     * @return array<array-key, SourceTarget>
     */
    public function declarations(OperationMetadata $operation, ReferenceResolver $references): array
    {
        $source = $operation->rawSource->get('responses');
        $version = $references->version($operation->rawSource);

        if ($source === null && in_array($version, [OpenApiVersion::OpenApi31, OpenApiVersion::OpenApi32], true)) {
            return [];
        }

        if ($source?->node->kind !== SourceKind::Object) {
            throw new InvalidOpenApiException('Responses must be an object of status declarations.', $source?->node->location ?? $operation->rawSource->node->location->child('responses'));
        }

        $responses = [];
        $pattern = $version === OpenApiVersion::Swagger20 ? '/\A(?:[1-5][0-9]{2}|default)\z/' : '/\A(?:[1-5][0-9]{2}|[1-5]XX|default)\z/';

        foreach ($source->node->members() as $status => $node) {
            if (str_starts_with((string) $status, 'x-')) {
                continue;
            }

            if (! preg_match($pattern, (string) $status)) {
                throw new InvalidOpenApiException("Unsupported response status [{$status}] for this OpenAPI version.", $node->location);
            }

            $responses[$status] = new SourceTarget($node, $source->address->child($status));
        }

        if ($responses === []) {
            throw new InvalidOpenApiException('Responses must contain at least one status or default declaration.', $source->node->location);
        }

        ksort($responses, SORT_STRING);

        return $responses;
    }

    /**
     * Normalize one selected response without consuming an impossible body.
     */
    public function normalize(string $status, SourceTarget $rawSource, OperationMetadata $operation, ReferenceResolver $references): Response
    {
        $source = $rawSource;
        $description = null;
        $seen = [];

        while (true) {
            if ($source->node->kind !== SourceKind::Object) {
                throw new InvalidOpenApiException('A response must be an object.', $source->node->location);
            }

            if (isset($seen[$source->address->key()])) {
                throw new InvalidOpenApiException('Cyclic response reference.', $source->node->location);
            }

            $seen[$source->address->key()] = true;
            $reference = $source->get('$ref');

            if ($reference === null) {
                break;
            }

            if (in_array($references->version($source), [OpenApiVersion::OpenApi31, OpenApiVersion::OpenApi32], true)) {
                $description ??= $source->get('description');
            }

            $source = $references->resolve($reference, ReferenceKind::Response);
        }

        $declaredDescription = $source->get('description');

        if ($declaredDescription?->node->kind !== SourceKind::String) {
            throw new InvalidOpenApiException('A response must declare a description string.', $declaredDescription?->node->location ?? $source->node->location->child('description'));
        }

        if ($description !== null && $description->node->kind !== SourceKind::String) {
            throw new InvalidOpenApiException('A response description override must be a string.', $description->node->location);
        }

        $headers = $this->headers->normalize($source->get('headers'), $references);
        $content = [];

        if ($operation->method !== 'HEAD' && ! in_array($status, ['204', '205', '304'], true)) {
            if ($references->version($source) === OpenApiVersion::Swagger20) {
                if (($schema = $source->get('schema')) !== null) {
                    $content = $this->media->swagger($operation, $references, 'produces', $source, $schema);
                }
            } elseif (($media = $source->get('content')) !== null) {
                $content = $this->media->content($media);
            }
        }

        return new Response(
            $status,
            $description?->node->string() ?? $declaredDescription->node->string(),
            $headers,
            $content,
            $rawSource,
            $source,
        );
    }
}
