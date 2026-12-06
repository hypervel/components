<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Closure;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\SourceNode;

readonly class SelectionConfiguration
{
    /**
     * Hold operation filters independently of their fluent builder.
     *
     * @param array<'method'|'operation'|'path'|'source'|'tag', list<string>> $includes
     * @param array<'method'|'operation'|'path'|'source'|'tag', list<string>> $excludes
     * @param array<string, list<SourceNode>> $includedExtensions
     * @param array<string, list<SourceNode>> $excludedExtensions
     * @param list<Closure(OperationMetadata): bool> $predicates
     */
    public function __construct(
        public string $definition,
        public array $includes,
        public array $excludes,
        public array $includedExtensions,
        public array $excludedExtensions,
        public bool $excludeDeprecated,
        public array $predicates,
    ) {
    }
}
