<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Normalization;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\Discriminator;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

class DiscriminatorNormalizer
{
    /**
     * Normalize discriminator declarations without discovering or selecting their cases.
     */
    public function normalize(Schema $schema, OpenApiVersion $version): ?Discriminator
    {
        $source = $schema->discriminator;

        if ($source === null) {
            return null;
        }

        if ($version === OpenApiVersion::Swagger20) {
            if ($source->node->kind !== SourceKind::String) {
                throw new InvalidOpenApiException('A Swagger discriminator must name a property.', $source->node->location);
            }

            return new Discriminator($source->node->string(), [], $source);
        }

        if ($source->node->kind !== SourceKind::Object) {
            throw new InvalidOpenApiException('A discriminator must be an object.', $source->node->location);
        }

        if ($version === OpenApiVersion::OpenApi32 && ($default = $source->get('defaultMapping')) !== null) {
            throw new InvalidOpenApiException('Discriminator defaultMapping is not supported.', $default->node->location);
        }

        $property = $source->get('propertyName');

        if ($property?->node->kind !== SourceKind::String) {
            throw new InvalidOpenApiException('A discriminator must declare a string propertyName.', $property?->node->location ?? $source->node->location->child('propertyName'));
        }

        $mapping = [];
        $values = $source->get('mapping');

        if ($values !== null) {
            if ($values->node->kind !== SourceKind::Object) {
                throw new InvalidOpenApiException('Discriminator mappings must be an object of schema names or references.', $values->node->location);
            }

            foreach ($values->node->members() as $tag => $value) {
                if ($value->kind !== SourceKind::String) {
                    throw new InvalidOpenApiException('A discriminator mapping must be a schema name or reference string.', $value->location);
                }

                $mapping[$tag] = new SourceTarget($value, $values->address->child($tag));
            }
        }

        return new Discriminator($property->node->string(), $mapping, $source);
    }
}
