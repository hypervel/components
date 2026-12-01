<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\PackageLayout;
use Hypervel\SdkGenerator\Output\Manifest;

readonly class GeneratedSdk
{
    /**
     * Return staged output without retaining the compilation graph or rendered PHP.
     *
     * @param list<string> $warnings
     */
    public function __construct(
        public PackageLayout $package,
        public string $stage,
        public Manifest $manifest,
        public int $selectedOperations,
        public int $skippedOperations,
        public array $warnings,
        public ?string $only = null,
        public ?string $previousManifest = null,
    ) {
    }
}
