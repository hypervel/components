<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\SchemaRegistry;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class ApiModel
{
    /**
     * Retain one source's selected operations and resolved contracts before artifact sharing.
     *
     * @param list<CompiledOperation> $operations
     * @param array<string, SchemaNode> $schemas
     * @param array<array-key, CompiledSecurityScheme> $security
     * @param array<string, string> $inputs file paths and original-byte hashes
     */
    public function __construct(
        public SourceTarget $entry,
        public OpenApiVersion $version,
        public ApiInfo $info,
        public ?Server $server,
        public SchemaRegistry $registry,
        public array $operations,
        public array $schemas,
        public array $security,
        public array $inputs,
    ) {
    }
}
