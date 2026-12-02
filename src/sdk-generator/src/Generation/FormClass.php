<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\OpenApi\Model\CompiledRequestBody;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\SdkGenerator\Rendering\SchemaDocumentation;

readonly class FormClass
{
    /**
     * Retain the declaration shared by requests with the same form encoding.
     *
     * @param array<array-key, string> $properties
     * @param array<array-key, SchemaDocumentation> $fieldDocumentation
     * @param list<string> $sensitive
     */
    public function __construct(
        public string $className,
        public string $path,
        public CompiledRequestBody $body,
        public SourceTarget $primary,
        public array $properties,
        public SchemaDocumentation $documentation,
        public array $fieldDocumentation,
        public array $sensitive,
    ) {
    }
}
