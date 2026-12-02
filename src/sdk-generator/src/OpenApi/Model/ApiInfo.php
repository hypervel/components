<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class ApiInfo
{
    /**
     * Retain the provider's API version independently of its OpenAPI feature line.
     */
    public function __construct(
        public string $title,
        public string $version,
        public ?string $description,
        public SourceTarget $rawSource,
    ) {
    }
}
