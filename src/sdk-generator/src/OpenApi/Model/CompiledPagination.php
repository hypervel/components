<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\Definition\PaginationConfiguration;

readonly class CompiledPagination
{
    /**
     * Retain the selected protocol and its operation-specific wire bindings.
     *
     * @param array<string, CompiledParameter> $parameters
     * @param non-empty-list<PaginationResponse> $responses
     */
    public function __construct(
        public PaginationConfiguration $configuration,
        public array $parameters,
        public array $responses,
    ) {
    }
}
