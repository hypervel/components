<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class DiscriminatorRequirement
{
    /**
     * Retain the tag check that makes an owning branch safe for concrete conversion.
     *
     * @param list<string> $tags
     * @param null|'anyOf'|'oneOf' $group
     */
    public function __construct(
        public string $property,
        public array $tags,
        public SourceTarget $owner,
        public ?string $group = null,
    ) {
    }
}
