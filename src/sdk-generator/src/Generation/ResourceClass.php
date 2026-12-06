<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\OpenApi\Model\CompiledOperation;
use Hypervel\SdkGenerator\OpenApi\SourceNode;

class ResourceClass
{
    /** @var array<string, array{operation: CompiledOperation, className: string}> */
    public array $requests = [];

    /** @var array<string, string> */
    public array $children = [];

    /**
     * Retain one resource's identity while its operations and children are assembled.
     *
     * @param non-empty-list<string> $segments
     */
    public function __construct(
        public readonly array $segments,
        public readonly string $directory,
        public readonly string $path,
        public readonly SourceNode $source,
    ) {
    }
}
