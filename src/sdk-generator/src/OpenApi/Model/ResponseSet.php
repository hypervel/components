<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

readonly class ResponseSet
{
    /**
     * Keep declaration precedence independent of selected conversion branches.
     *
     * @param list<int|string> $declarations
     * @param list<CompiledResponse> $branches
     * @param list<string> $warnings
     */
    public function __construct(
        public array $declarations,
        public array $branches,
        public array $warnings = [],
    ) {
    }
}
