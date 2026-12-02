<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Closure;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class NamingConfiguration
{
    /**
     * Retain exact names and the naming callback independently of their builder.
     *
     * @param list<array{schema: string, name: string, source: ?string}> $schemas
     * @param list<array{operation: string, name: string, source: ?string, path: ?string, method: ?string}> $operations
     * @param list<array{resource: ResourcePath, name: string, source: ?string}> $resources
     * @param list<array{schema: string, property: string, name: string, source: ?string}> $properties
     * @param null|Closure(string, NameKind, SourceNode, list<SourceTarget>): ?string $resolver
     */
    public function __construct(
        public string $definition,
        public array $schemas,
        public array $operations,
        public array $resources,
        public array $properties,
        public ?Closure $resolver,
    ) {
    }
}
