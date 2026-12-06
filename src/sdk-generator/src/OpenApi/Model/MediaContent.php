<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class MediaContent
{
    /**
     * Retain a representation's schema and encoding without consuming their graphs.
     */
    public function __construct(
        public MediaType $type,
        public ?SourceTarget $schema,
        public ?SourceTarget $encoding,
        public SourceTarget $rawSource,
        public bool $unspecified = false,
    ) {
    }
}
