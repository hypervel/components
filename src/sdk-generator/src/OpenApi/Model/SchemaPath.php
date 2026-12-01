<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\Definition\ExternalTypeMapping;

readonly class SchemaPath
{
    /**
     * Retain literal access steps and the selected schema or an explicitly mapped opaque leaf.
     *
     * @param list<int|string> $segments
     * @param list<'array'|'object'> $containers
     */
    public function __construct(
        public array $segments,
        public array $containers,
        public ?SchemaUse $schema,
        public string|ExternalTypeMapping|null $opaqueType = null,
    ) {
    }
}
