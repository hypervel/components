<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\Definition\DefinitionConfiguration;
use Hypervel\SdkGenerator\Definition\ResourcePath;

readonly class SdkModel
{
    /**
     * Supply immutable generation input without retaining resolver or selector caches.
     *
     * @param array<array-key, ApiModel> $sources
     * @param array<string, non-empty-list<ResourcePath>> $groups
     * @param list<string> $warnings
     */
    public function __construct(
        public DefinitionConfiguration $definition,
        public array $sources,
        public Server $server,
        public array $groups,
        public array $warnings,
        public ?string $only = null,
        public int $skippedOperations = 0,
    ) {
    }
}
