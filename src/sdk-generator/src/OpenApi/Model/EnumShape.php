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
     * @param null|'int'|'string' $backingType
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

    /**
     * Return a backed enum member's value in its backing type.
     */
    public function caseValue(SourceNode $member): int|string
    {
        // @phpstan-ignore cast.int (resolve() rejects container values and, outside scalar mode, big integers)
        return $this->backingType === 'int' ? (int) $member->value : $member->string();
    }
}
