<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class ObjectShape
{
    /**
     * Retain object membership and intersecting value schemas for type resolution.
     * An empty constraint list allows any value; false disallows additional keys.
     *
     * @param array<array-key, non-empty-list<SourceTarget>> $properties
     * @param list<string> $required
     * @param false|list<SourceTarget> $additionalProperties
     * @param list<string> $excluded
     * @param list<string> $directionExcluded
     * @param list<string> $warnings
     */
    public function __construct(
        public array $properties,
        public array $required,
        public false|array $additionalProperties,
        public array $excluded,
        public array $directionExcluded,
        public array $warnings,
    ) {
    }
}
