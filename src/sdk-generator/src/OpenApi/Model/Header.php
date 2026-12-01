<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class Header
{
    /**
     * Retain a response or multipart header without collapsing repeated wire values.
     */
    public function __construct(
        public string $name,
        public ?SourceTarget $schema,
        public ?MediaType $contentType,
        public ?string $style,
        public bool $explode,
        public ?string $collectionFormat,
        public bool $required,
        public bool $deprecated,
        public ?string $description,
        public SourceTarget $rawSource,
        public SourceTarget $declaration,
    ) {
    }
}
