<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class Encoding
{
    /**
     * Retain an explicit field encoding without inventing schema-dependent defaults.
     *
     * @param list<MediaType> $contentTypes
     * @param array<array-key, Header> $headers
     */
    public function __construct(
        public array $contentTypes,
        public ?string $style,
        public bool $explode,
        public bool $allowReserved,
        public array $headers,
        public SourceTarget $rawSource,
    ) {
    }
}
