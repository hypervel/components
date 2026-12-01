<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Options;

use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;

readonly class ParseOptions
{
    /**
     * Configure parsing without retaining input or per-document state.
     */
    public function __construct(
        public Version $version = Version::Yaml12,
        public ?Schema $schema = null,
        public bool $strict = true,
        public bool $stringKeys = false,
        public bool $keepSourceTokens = false,
        public int $maxDepth = Yaml::DEFAULT_MAX_DEPTH,
        public ?int $maxNodes = null,
    ) {
        if ($maxDepth < 1) {
            throw new InvalidArgumentException('The maximum node depth must be at least one.');
        }

        if ($maxNodes !== null && $maxNodes < 0) {
            throw new InvalidArgumentException('The maximum node count cannot be negative.');
        }
    }
}
