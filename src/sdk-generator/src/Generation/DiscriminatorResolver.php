<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\OpenApi\Model\Discriminator;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Normalization\DiscriminatorNormalizer;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaRegistry;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function is_string;

class DiscriminatorResolver
{
    private readonly SchemaRegistry $registry;

    /**
     * Resolve selected discriminator declarations within one configured source.
     */
    public function __construct(
        private readonly ReferenceResolver $references,
        private readonly DiscriminatorNormalizer $normalizer,
        private readonly TypeSelector $policies,
    ) {
        $this->registry = $references->registry();
    }

    /**
     * Apply a reachable named policy and resolve its explicit case targets.
     */
    public function resolve(Schema $schema, ?string $name = null): ?Discriminator
    {
        $source = $schema->rawSource;
        $discriminator = $this->normalizer->normalize($schema, $this->references->version($source));
        $override = $name === null ? null : $this->policies->discriminator($name, $source->node->location->source);

        if ($override === null && $discriminator === null) {
            return null;
        }

        $mapping = [];

        foreach ($override === null ? $discriminator->mapping : $override['mapping'] as $tag => $value) {
            $mapping[$tag] = $this->target($value, $source);
        }

        return new Discriminator(
            $override === null ? $discriminator->property : $override['property'],
            $mapping,
            $override === null ? $discriminator->rawSource : $source,
        );
    }

    /**
     * Prefer entry-component names while retaining schema scope for URI mappings.
     */
    private function target(string|SourceTarget $value, SourceTarget $context): SourceTarget
    {
        $name = is_string($value) ? $value : $value->node->string();

        if (($target = $this->registry->find($name)) !== null) {
            return $target;
        }

        return is_string($value)
            ? $this->references->resolveUri($value, $context, ReferenceKind::Schema)
            : $this->references->resolve($value, ReferenceKind::Schema);
    }
}
