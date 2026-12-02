<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Closure;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;

readonly class GroupingConfiguration
{
    /**
     * Hold resource placement policies for one definition.
     *
     * @param array<array-key, string> $primaryTags
     * @param null|(Closure(OperationMetadata): (null|ResourcePath)) $resolver
     */
    public function __construct(
        public string $definition,
        public bool $allTags,
        public array $primaryTags,
        public ?Closure $resolver,
    ) {
    }
}
