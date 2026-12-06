<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class DiscriminatorCases
{
    /**
     * Keep concrete-root tags separate from uses needing another case factory.
     *
     * @param list<string> $concreteTags
     * @param array<array-key, SchemaUse> $cases
     */
    public function __construct(
        public Discriminator $discriminator,
        public SourceTarget $owner,
        public array $concreteTags,
        public array $cases,
        public ?DiscriminatorRequirement $requirement = null,
        public ?SourceTarget $root = null,
    ) {
    }
}
