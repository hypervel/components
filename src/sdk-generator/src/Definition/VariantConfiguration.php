<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\OpenApi\MediaType;

readonly class VariantConfiguration
{
    /**
     * Retain a named operation overlay without copying the source operation.
     *
     * @param list<MediaType> $requestMedia
     * @param list<MediaType> $accept
     */
    public function __construct(
        public string $name,
        public ?ParameterConfiguration $parameters,
        public array $requestMedia,
        public array $accept,
        public ?ResponseConfiguration $response,
        public ?Transport $transport,
        public bool $paginate = true,
    ) {
    }
}
