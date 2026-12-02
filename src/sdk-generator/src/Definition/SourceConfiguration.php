<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\OpenApi\SourceFiles;
use Hypervel\SdkGenerator\OpenApi\SourcePatch;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;

readonly class SourceConfiguration
{
    /**
     * Retain validated source settings for one generation run.
     *
     * @param array<string, string> $aliases
     * @param array<string, list<SourcePatch>> $patches
     */
    public function __construct(
        public SourcePointer $entry,
        public SourceFiles $files,
        public string $root,
        public ?string $revision,
        public ?string $namespace,
        public array $aliases,
        public array $patches,
    ) {
    }
}
