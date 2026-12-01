<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

readonly class PaginationResponse
{
    /**
     * Keep pagination extraction separate from the ordinary response envelope.
     *
     * @param array<string, SchemaPath|string> $fields body paths or plain header names
     */
    public function __construct(
        public CompiledResponse $response,
        public SchemaPath $items,
        public array $fields,
    ) {
    }
}
