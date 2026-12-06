<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function in_array;

class RawBodyResolver
{
    /**
     * Share legacy reference semantics across request and response bodies.
     */
    public function __construct(private readonly ReferenceResolver $references)
    {
    }

    /**
     * Recognize legacy raw roots without interpreting nested schemas or ignored ref siblings.
     */
    public function resolve(SourceTarget $source): ?SourceTarget
    {
        $seen = [];

        while (in_array($version = $this->references->version($source), [OpenApiVersion::Swagger20, OpenApiVersion::OpenApi30], true)) {
            $key = $source->address->key();

            if (isset($seen[$key])) {
                throw new InvalidOpenApiException('Cyclic body schema reference.', $source->node->location);
            }

            $seen[$key] = true;

            if (($reference = $source->get('$ref')) !== null) {
                $source = $this->references->resolve($reference, ReferenceKind::Schema);
                continue;
            }

            $type = $source->get('type')?->node->value;

            $raw = ($version === OpenApiVersion::Swagger20 && $type === 'file')
                || ($type === 'string' && $source->get('format')?->node->value === 'binary');

            return $raw ? $source : null;
        }

        return null;
    }
}
