<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class PathItem
{
    /**
     * Retain the route occurrence and each resolved field's original address.
     *
     * @param array<int|string, SourceTarget> $fields
     */
    public function __construct(
        public SourceTarget $rawSource,
        public array $fields,
    ) {
    }
}
