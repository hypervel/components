<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\OpenApi\SourceNode;

readonly class ParameterConfiguration
{
    /**
     * Retain input policies independently of their mutable builder.
     *
     * @param list<array{name: string, in: ?string, action: 'exclude'|'fixed'|'required', value: ?SourceNode}> $bindings
     */
    public function __construct(public array $bindings)
    {
    }
}
