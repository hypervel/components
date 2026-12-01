<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class Discriminator
{
    /**
     * Retain the wire property and source-located mappings before case resolution.
     *
     * @param array<array-key, SourceTarget> $mapping
     */
    public function __construct(
        public string $property,
        public array $mapping,
        public SourceTarget $rawSource,
    ) {
    }
}
