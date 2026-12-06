<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\OpenApi\SourceNode;

readonly class EnumShape
{
    /**
     * Retain enum representation and non-null cases with their original source locations.
     *
     * @param list<string> $types
     * @param list<SourceNode> $values
     */
    public function __construct(
        public EnumMode $mode,
        public ?string $backingType,
        public array $types,
        public array $values,
        public bool $closed = true,
    ) {
    }
}
